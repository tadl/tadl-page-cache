<?php

namespace TADL\PageCache;

add_action( 'wp_ajax_tadl_page_cache_search_pages', __NAMESPACE__ . '\\search_cache_pages' );

function search_cache_pages(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( null, 403 );
	}
	check_ajax_referer( 'tadl_page_cache_search_pages' );

	$input  = $_POST['search'] ?? '';
	$search = is_string( $input ) && strlen( $input ) <= 480 ? sanitize_text_field( wp_unslash( $input ) ) : '';
	if ( ! preg_match( '/\A.{2,120}\z/u', $search ) ) {
		wp_send_json_success( array() );
	}

	$limit = 12;
	$args  = array(
		'post_type'              => 'page',
		'post_status'            => 'publish',
		'has_password'           => false,
		'posts_per_page'         => $limit,
		'cache_results'          => false,
		'update_post_meta_cache' => false,
		'update_post_term_cache' => false,
	);
	$slug   = sanitize_title_for_query( basename( rtrim( $search, '/' ) ) );
	$exact  = '' === $slug ? array() : get_posts( $args + array( 'post_name__in' => array( $slug ) ) );
	$titles = get_posts( $args + array(
		's'              => $search,
		'search_columns' => array( 'post_title' ),
		'orderby'        => 'relevance',
	) );

	$results = array();
	foreach ( array_merge( $exact, $titles ) as $page ) {
		if ( 'page' !== $page->post_type || 'publish' !== $page->post_status || '' !== $page->post_password ) {
			continue;
		}
		$link = get_permalink( $page );
		$path = is_string( $link ) ? cache_path_from_permalink( $link ) : null;
		if ( null === $path || isset( $results[ $path ] ) ) {
			continue;
		}
		$title = wp_specialchars_decode( trim( wp_strip_all_tags( $page->post_title, true ) ), ENT_QUOTES );
		$results[ $path ] = array( 'title' => '' === $title ? __( '(Untitled)', 'tadl-page-cache' ) : $title, 'path' => $path );
		if ( count( $results ) >= $limit ) {
			break;
		}
	}
	wp_send_json_success( array_values( $results ) );
}

function cache_path_from_permalink( string $link ): ?string {
	$url = wp_parse_url( $link );
	if ( ! is_array( $url ) || ! isset( $url['scheme'], $url['host'] ) ||
		isset( $url['user'] ) || isset( $url['pass'] ) || isset( $url['query'] ) || isset( $url['fragment'] ) ) {
		return null;
	}
	$path   = $url['path'] ?? '/';
	if ( ! valid_path( $path ) ) {
		return null;
	}
	$target = settings_from_input( $path, (string) DEFAULT_TTL );
	$origin = strtolower( $url['scheme'] . '://' . $url['host'] ) . ( isset( $url['port'] ) ? ':' . $url['port'] : '' );
	return null !== $target && $origin === $target['origin'] ? $path : null;
}
