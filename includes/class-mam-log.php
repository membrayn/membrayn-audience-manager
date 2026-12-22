<?php
defined( 'ABSPATH' ) || exit;

/**
 * Small error log (last 50 entries) shown on the Status page, so problems on a
 * client's site can be diagnosed without server access. Never log personal data
 * or secrets here.
 */
class MAM_Log {

	const OPTION = 'mam_error_log';
	const MAX    = 50;

	public static function add( $level, $message ) {
		$log = get_option( self::OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				't' => MAM_Util::now(),
				'l' => sanitize_key( $level ),
				'm' => mb_substr( wp_strip_all_tags( (string) $message ), 0, 500 ),
			)
		);
		update_option( self::OPTION, array_slice( $log, 0, self::MAX ), false );
	}

	public static function all() {
		$log = get_option( self::OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	public static function clear() {
		delete_option( self::OPTION );
	}
}
