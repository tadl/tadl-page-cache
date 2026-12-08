<?php

namespace TADL\PageCache;

use Tribe\Events\Views\V2\Rest_Endpoint;

/** Match only the exact public Views v2 token generated for the current guest. */
function calendar_guest_nonce_markup( ?int &$expires_by ): ?string {
	$expires_by = null;
	if ( ! class_exists( Rest_Endpoint::class, false ) || ! is_callable( array( Rest_Endpoint::class, 'get_rest_nonces' ) ) ||
		! defined( Rest_Endpoint::class . '::NONCE_ACTION' ) || '_view_rest' !== Rest_Endpoint::NONCE_ACTION ||
		get_current_user_id() || has_filter( 'tec_events_views_v2_get_rest_nonces' ) ) {
		return null;
	}
	$life = apply_filters( 'nonce_life', DAY_IN_SECONDS, Rest_Endpoint::NONCE_ACTION );
	if ( ! is_int( $life ) || $life < 4 ) {
		return null;
	}
	$issued_at = time();
	$native    = Rest_Endpoint::get_rest_nonces();
	$primary   = $native['tvn1'] ?? null;
	if ( array_keys( $native ) !== array( 'tvn1', 'tvn2' ) || '' !== $native['tvn2'] || ! is_string( $primary ) ||
		1 !== preg_match( '/\A[a-f0-9]{10}\z/', $primary ) ) {
		return null;
	}
	// WordPress accepts a nonce in the current and previous tick. A freshly generated
	// nonce has at least half its lifetime left. Round down and leave one second of margin.
	$expires_by = $issued_at + intdiv( $life, 2 ) - 1;
	return "<script data-js='tribe-events-view-nonce-data' type='application/json'>" . wp_json_encode( $native ) . '</script>';
}
