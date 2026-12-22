<?php
defined( 'ABSPATH' ) || exit;

/**
 * Internal event bus. Notifications, and later webhooks and workflows,
 * all subscribe to the same events instead of being called directly.
 *
 * Listen with:  add_action( 'mam_event_entry_created', function ( $payload ) {} );
 * or to all:    add_action( 'mam_event', function ( $name, $payload ) {}, 10, 2 );
 */
class MAM_Events {

	public static function dispatch( $name, array $payload = array() ) {
		do_action( 'mam_event', $name, $payload );
		do_action( 'mam_event_' . str_replace( '.', '_', $name ), $payload );
	}
}
