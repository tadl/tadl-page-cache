<?php
/**
 * Plugin Name:       TADL Page Cache
 * Description:       Serve public pages from a bounded disk cache.
 * Version:           0.6.3
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  tadl-site-versions
 * Author:            Traverse Area District Library
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tadl-page-cache
 * Update URI:        https://wordpress.tools.tadl.org/plugins/tadl-page-cache
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/runtime.php';
require_once __DIR__ . '/includes/admin.php';
( require __DIR__ . '/includes/tadl-plugin-updates.php' )( __FILE__ );

if ( isset( $GLOBALS['tadl_page_cache_request'] ) ) {
	$request = $GLOBALS['tadl_page_cache_request'];
	unset( $GLOBALS['tadl_page_cache_request'] );
	add_action( 'template_redirect', static function () use ( $request ): void {
		\TADL\PageCache\capture_response( $request );
	}, PHP_INT_MAX );
}

add_action( 'admin_menu', static function (): void {
	add_options_page( 'TADL Page Cache', 'TADL Page Cache', 'manage_options', 'tadl-page-cache', '\TADL\PageCache\settings_page' );
} );
add_action( 'admin_post_tadl_page_cache', '\TADL\PageCache\handle_settings' );
register_deactivation_hook( __FILE__, '\TADL\PageCache\disable' );

add_filter( 'site_status_page_cache_supported_cache_headers', static function ( array $headers ): array {
	$headers['x-tadl-page-cache'] = static function ( $value ): bool {
		return 'HIT' === $value;
	};
	return $headers;
} );

add_action( 'wp_after_insert_post', static function ( $post_id, $post, $update, $previous ): void {
	if ( 'revision' !== $post->post_type && ( 'publish' === $post->post_status || ( $previous && 'publish' === $previous->post_status ) ) ) {
		\TADL\PageCache\purge();
	}
}, 10, 4 );
add_action( 'deleted_post', static function ( $post_id, $post ): void {
	if ( 'revision' !== $post->post_type ) {
		\TADL\PageCache\purge();
	}
}, 10, 2 );
foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $action ) {
	add_action( $action, static function ( $meta_id, $post_id, $key ): void {
		// Avada and PDF Embed counters change independently of the public markup.
		$ignored_keys = array(
			'_edit_lock', '_edit_last',
			'avada_post_views_count', 'avada_today_post_views_count', 'avada_post_views_count_today_date',
			'_wp_pdf_embed_views', '_wp_pdf_embed_downloads',
		);
		if ( ! in_array( $key, $ignored_keys, true ) && 'publish' === get_post_status( $post_id ) ) {
			\TADL\PageCache\purge();
		}
	}, 10, 3 );
}

$purge_public_comment = static function ( $comment_id, $comment ): void {
	if ( '1' === (string) $comment->comment_approved ) {
		\TADL\PageCache\purge();
	}
};
add_action( 'wp_insert_comment', $purge_public_comment, 10, 2 );
add_action( 'deleted_comment', $purge_public_comment, 10, 2 );
unset( $purge_public_comment );
add_action( 'edit_comment', static function ( $comment_id ): void {
	if ( 'approved' === wp_get_comment_status( $comment_id ) ) {
		\TADL\PageCache\purge();
	}
} );
add_action( 'transition_comment_status', static function ( $new_status, $old_status ): void {
	if ( 'approved' === $new_status || 'approved' === $old_status ) {
		\TADL\PageCache\purge();
	}
}, 10, 2 );

// Attachment edits and direct term removals can bypass wp_after_insert_post and set_object_terms.
foreach ( array(
	'attachment_updated', 'created_term', 'edited_term', 'delete_term', 'set_object_terms', 'deleted_term_relationships',
	'wp_update_nav_menu', 'switch_theme', 'upgrader_process_complete', 'tadl_page_cache_purge',
) as $action ) {
	add_action( $action, '\TADL\PageCache\purge', 10, 0 );
}

// These public display options can also be added for the first time or reset.
foreach ( array( 'tadl_search_mode', 'tadl_navigation_mode', 'tadl_section_visibility', 'wp_newsletter_feed_url' ) as $option ) {
	foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
		add_action( $prefix . $option, '\TADL\PageCache\purge', 10, 0 );
	}
}

add_action( 'updated_option', static function ( $option ): void {
	if ( in_array( $option, array( 'home', 'siteurl' ), true ) ) {
		\TADL\PageCache\disable();
	} elseif ( in_array( $option, array(
		'active_plugins', 'blogname', 'blogdescription', 'blog_public', 'show_on_front', 'page_on_front', 'page_for_posts', 'mailchimp_top_bar',
		'permalink_structure', 'posts_per_page', 'timezone_string', 'gmt_offset', 'date_format', 'time_format', 'sidebars_widgets',
	), true ) || 0 === strpos( $option, 'theme_mods_' ) || 0 === strpos( $option, 'widget_' ) ) {
		\TADL\PageCache\purge();
	}
} );
