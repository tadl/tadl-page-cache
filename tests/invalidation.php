<?php
/** Run only with a fresh disposable WordPress site with both cache and stats active. */

namespace TADL\SiteStats {
	// Test signed-out tracking markup in a local fixture. Never load a Google tag.
	function wp_get_environment_type(): string {
		return 'production';
	}
}

namespace {
	use function TADL\PageCache\cache_directory;
	use function TADL\PageCache\request_to_cache;
	use function TADL\PageCache\save_state;
	use function TADL\PageCache\serve_entry;
	use function TADL\PageCache\write_entry;

	function verify_result( bool $ok, string $message ): void {
		if ( ! $ok ) {
			throw new RuntimeException( $message );
		}
	}

	verify_result( 'cli' === PHP_SAPI && '1' === getenv( 'TADL_CACHE_INTEGRATION' ), 'Set TADL_CACHE_INTEGRATION=1 only for a fresh local fixture.' );
	$root = realpath( $argv[1] );
	define( 'WP_DEBUG_DISPLAY', false );
	define( 'TADL_PAGE_CACHE_DIR', dirname( $root ) );
	$_SERVER['HTTP_HOST'] = '127.0.0.1';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI'] = '/first/';
	require $root . '/wp-load.php';
	verify_result( 'local' === wp_get_environment_type() && defined( 'TADL\SiteStats\VERSION' ) && null === cache_directory(), 'Need a fresh local fixture with Site Stats.' );
	$directory = cache_directory( true );
	$paths = array( '/first/', '/second/' );
	verify_result( save_state( $directory, array( 'origin' => 'http://127.0.0.1', 'paths' => $paths, 'ttl' => 120 ) ), 'Initialize page cache.' );

	function pages( bool $warm, bool $expected = true ): void {
		global $paths;
		foreach ( $paths as $path ) {
			$_SERVER['REQUEST_URI'] = $path;
			$request = request_to_cache( $reason );
			verify_result( null !== $request, 'Unexpected bypass ' . ( $reason['code'] ?? '' ) );
			if ( $warm ) {
				verify_result( 'stored' === write_entry( $request, array( 'Content-Type: text/html' ), '<!doctype html>' . $path ), 'Warm both pages.' );
			}
			ob_start();
			$hit = serve_entry( $request );
			ob_end_clean();
			verify_result( $expected === $hit, 'Unexpected cache result for ' . $path );
		}
	}

	$post = wp_insert_post( array( 'post_title' => 'Fixture', 'post_status' => 'publish' ) );
	$pdf = wp_insert_attachment( array( 'post_title' => 'Document', 'post_status' => 'inherit', 'post_mime_type' => 'application/pdf' ), false, $post );
	verify_result( 'publish' === get_post_status( $pdf ), 'Attachment must resolve to published.' );
	pages( true );
	foreach ( array( '_wp_pdf_embed_views', '_wp_pdf_embed_downloads' ) as $key ) {
		add_post_meta( $pdf, $key, 1 );
		pages( false );
		update_post_meta( $pdf, $key, 2 );
		pages( false );
	}
	update_post_meta( $pdf, '_wp_attachment_image_alt', 'Example' );
	pages( false, false );
	pages( true );
	verify_result( $pdf === wp_update_post( array( 'ID' => $pdf, 'post_title' => 'New document title' ), true ), 'Update the attachment title.' );
	pages( false, false );
	$tag = wp_insert_term( 'Example topic', 'post_tag' );
	verify_result( ! is_wp_error( $tag ), 'Create a topic.' );
	$tag_id = (int) $tag['term_id'];
	wp_set_object_terms( $post, $tag_id, 'post_tag' );
	verify_result( has_term( $tag_id, 'post_tag', $post ), 'Assign the topic.' );
	pages( true );
	verify_result( true === wp_remove_object_terms( $post, $tag_id, 'post_tag' ), 'Remove a topic directly.' );
	pages( false, false );
	pages( true );
	wp_update_post( array( 'ID' => $post, 'post_title' => 'Updated' ) );
	pages( false, false );
	foreach ( array( 'tadl_search_mode', 'tadl_navigation_mode', 'tadl_section_visibility', 'wp_newsletter_feed_url' ) as $option ) {
		pages( true );
		add_option( $option, 'initial' );
		pages( false, false );
		pages( true );
		update_option( $option, 'changed' );
		pages( false, false );
		pages( true );
		delete_option( $option );
		pages( false, false );
	}

	$option = TADL\SiteStats\SETTINGS_OPTION;
	$settings = array( 'tracking_enabled' => true, 'tracking_host' => '127.0.0.1', 'tracking_consent' => 'not_required', 'measurement_id' => 'G-TEST' );
	pages( true );
	add_option( $option, $settings );
	pages( false, false );
	pages( true );
	$settings['report_roles'] = array( 'editor' );
	update_option( $option, $settings );
	pages( false );
	foreach ( array( 'tracking_consent' => 'required', 'measurement_id' => 'G-NEXT', 'tracking_host' => 'example.org', 'tracking_enabled' => false ) as $field => $value ) {
		$settings[ $field ] = $value;
		update_option( $option, $settings );
		pages( false, false );
		if ( 'tracking_consent' === $field ) {
			TADL\SiteStats\enqueue_tracking();
			$config = wp_scripts()->get_data( 'wp-site-stats-tracking', 'before' );
			verify_result( false !== strpos( implode( '', $config ), '"requireConsent":true' ), 'Render opt-in tracking configuration.' );
		}
		pages( true );
	}
	wp_dequeue_script( 'wp-site-stats-tracking' );
	TADL\SiteStats\enqueue_tracking();
	verify_result( ! wp_script_is( 'wp-site-stats-tracking', 'enqueued' ), 'Disabled tag stays off.' );
	delete_option( $option );
	pages( false, false );
	echo "Cache invalidation checks passed.\n";
}
