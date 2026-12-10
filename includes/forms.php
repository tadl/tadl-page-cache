<?php

namespace TADL\PageCache;

use WP_HTML_Tag_Processor;

/** Return the position of the render-time field in the stock Mailchimp Top Bar. */
function mailchimp_form_region( string $body ): ?array {
	if ( ! defined( 'MAILCHIMP_TOP_BAR_VERSION' ) || '1.7.8' !== MAILCHIMP_TOP_BAR_VERSION ||
		! class_exists( 'MailChimp\TopBar\Bar', false ) ) {
		return null;
	}
	$start = strpos( $body, '<!-- Mailchimp Top Bar v1.7.8 - https://wordpress.org/plugins/mailchimp-top-bar/ -->' );
	$end   = false === $start ? false : strpos( $body, '<!-- / Mailchimp Top Bar -->', $start );
	if ( false === $end ) {
		return null;
	}

	$region = substr( $body, $start, $end - $start );
	$tags   = new WP_HTML_Tag_Processor( $region );
	if ( ! $tags->next_tag() || 'DIV' !== $tags->get_tag() || 'mailchimp-top-bar' !== $tags->get_attribute( 'id' ) ||
		! $tags->next_tag() || 'DIV' !== $tags->get_tag() || 'mctb-bar' !== $tags->get_attribute( 'class' ) ||
		! $tags->next_tag() || 'FORM' !== $tags->get_tag() || 'post' !== $tags->get_attribute( 'method' ) ||
		array( 'method' ) !== $tags->get_attribute_names_with_prefix( '' ) ) {
		return null;
	}

	$fields = array(
		'email'           => 'email',
		'email_confirm'   => 'text',
		''                => 'submit',
		'_mctb'           => 'hidden',
		'_mctb_no_js'      => 'hidden',
		'_mctb_timestamp' => 'hidden',
	);
	$closed    = false;
	$timestamp = null;
	$marker    = 'TADL_PAGE_CACHE_FORM_TIMESTAMP';
	while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
		$tag = $tags->get_tag();
		if ( 'FORM' === $tag ) {
			if ( $closed || ! $tags->is_tag_closer() ) {
				return null;
			}
			$closed = true;
		} elseif ( 'INPUT' === $tag ) {
			$name  = $tags->get_attribute( 'name' ) ?? '';
			$value = $tags->get_attribute( 'value' );
			if ( $closed || ! is_string( $name ) || ! isset( $fields[ $name ] ) ||
				$fields[ $name ] !== $tags->get_attribute( 'type' ) ||
				null !== $tags->get_attribute( 'form' ) || null !== $tags->get_attribute( 'formmethod' ) ||
				( in_array( $name, array( 'email', 'email_confirm' ), true ) && ! in_array( $value, array( null, '' ), true ) ) ||
				( in_array( $name, array( '_mctb', '_mctb_no_js' ), true ) && '1' !== $value ) ) {
				return null;
			}
			if ( '_mctb_timestamp' === $name ) {
				$timestamp = $value;
				$tags->set_attribute( 'value', $marker );
			}
			unset( $fields[ $name ] );
		} elseif ( in_array( $tag, array( 'BUTTON', 'SELECT', 'TEXTAREA', 'SCRIPT', 'IFRAME', 'TEMPLATE' ), true ) ) {
			return null;
		}
	}
	if ( ! $closed || $fields || $tags->paused_at_incomplete_token() || ! is_string( $timestamp ) ||
		1 !== preg_match( '/\A[0-9]{10}\z/', $timestamp ) || (int) $timestamp < (int) ( $_SERVER['REQUEST_TIME'] ?? time() ) ||
		(int) $timestamp > time() ) {
		return null;
	}

	// Find the exact byte range from the parsed attribute. Cache hits run before the HTML API loads.
	$marked = $tags->get_updated_html();
	$offset = strpos( $marked, $marker );
	if ( false === $offset || $region !== substr_replace( $marked, $timestamp, $offset, strlen( $marker ) ) ) {
		return null;
	}
	return array( 'start' => $start, 'length' => $end - $start, 'timestamp' => $start + $offset );
}

/** Public GET forms can be cached regardless of their accessibility role. */
function form_bypass_reason( string $body, ?int &$timestamp_offset ): ?string {
	$timestamp_offset = null;
	if ( false === stripos( $body, '<form' ) && false === stripos( $body, '<input' ) && false === stripos( $body, 'formmethod' ) ) {
		return null;
	}
	if ( ! class_exists( WP_HTML_Tag_Processor::class, false ) ) {
		return 'page_form';
	}
	$mailchimp = mailchimp_form_region( $body );
	if ( null !== $mailchimp ) {
		$body = substr_replace( $body, '', $mailchimp['start'], $mailchimp['length'] );
	}
	$tags = new WP_HTML_Tag_Processor( $body );
	while ( $tags->next_tag() ) {
		$tag = $tags->get_tag();
		if ( ! in_array( $tag, array( 'FORM', 'BUTTON', 'INPUT' ), true ) ) {
			continue;
		}
		if ( 'INPUT' === $tag && 'password' === strtolower( (string) $tags->get_attribute( 'type' ) ) ) {
			return 'page_token';
		}
		$method = $tags->get_attribute( 'FORM' === $tag ? 'method' : 'formmethod' );
		if ( null !== $method && ( ! is_string( $method ) || 'get' !== strtolower( $method ) ) ) {
			return 'page_form';
		}
	}
	if ( $tags->paused_at_incomplete_token() ) {
		return 'page_form';
	}
	$timestamp_offset = $mailchimp['timestamp'] ?? null;
	return null;
}
