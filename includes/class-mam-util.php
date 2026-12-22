<?php
defined( 'ABSPATH' ) || exit;

/**
 * Small shared helpers.
 */
class MAM_Util {

	/** Current UTC time in MySQL format. All timestamps are stored in UTC. */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/** Format a stored UTC time in the site's timezone. Returns escaped output. */
	public static function fmt( $gmt ) {
		if ( ! $gmt ) {
			return '';
		}
		return esc_html( get_date_from_gmt( $gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) );
	}

	/** Capability check. Site administrators can always do everything. */
	public static function can( $cap ) {
		return current_user_can( $cap ) || current_user_can( 'manage_options' );
	}

	public static function ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Replace {tags} in $text using $map. Unknown tags are removed when $strip is true.
	 */
	public static function merge( $text, $map, $strip = true ) {
		return preg_replace_callback(
			'/\{([a-zA-Z0-9_]+)\}/',
			function ( $m ) use ( $map, $strip ) {
				if ( array_key_exists( $m[1], $map ) ) {
					return $map[ $m[1] ];
				}
				return $strip ? '' : $m[0];
			},
			(string) $text
		);
	}

	/** Neutralise spreadsheet formula injection in exported cells. */
	public static function csv_cell( $v ) {
		$v = (string) $v;
		if ( '' !== $v && false !== strpos( "=+-@\t\r", $v[0] ) ) {
			$v = "'" . $v;
		}
		return $v;
	}

	public static function statuses() {
		return array(
			'new'         => __( 'New', 'membrayn-audience-manager' ),
			'in_progress' => __( 'In progress', 'membrayn-audience-manager' ),
			'resolved'    => __( 'Resolved', 'membrayn-audience-manager' ),
			'spam'        => __( 'Spam', 'membrayn-audience-manager' ),
		);
	}

	public static function json( $data ) {
		return wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/** Flatten an entry value (string or array) for display, export or email. */
	public static function flat( $v ) {
		return is_array( $v ) ? implode( ', ', $v ) : (string) $v;
	}
}
