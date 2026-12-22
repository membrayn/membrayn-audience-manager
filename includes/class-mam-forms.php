<?php
defined( 'ABSPATH' ) || exit;

/**
 * Conditional logic evaluation. Used identically for field visibility and
 * conditional notifications. The same rules are mirrored in assets/js/front.js.
 */
class MAM_Logic {

	public static function ops() {
		return array( 'is', 'isnot', 'contains', 'notcontains', 'empty', 'notempty' );
	}

	public static function evaluate( $logic, $vals ) {
		if ( empty( $logic['rules'] ) || ! is_array( $logic['rules'] ) ) {
			return true;
		}
		$any = ( isset( $logic['match'] ) && 'any' === $logic['match'] );
		foreach ( $logic['rules'] as $r ) {
			$ok = self::rule( $r, $vals );
			if ( $any && $ok ) {
				return true;
			}
			if ( ! $any && ! $ok ) {
				return false;
			}
		}
		return ! $any;
	}

	public static function rule( $r, $vals ) {
		$v   = isset( $vals[ $r['field'] ] ) ? $vals[ $r['field'] ] : '';
		$arr = is_array( $v ) ? array_map( 'strval', $v ) : array( (string) $v );
		$empty = true;
		foreach ( $arr as $x ) {
			if ( '' !== $x ) {
				$empty = false;
				break;
			}
		}
		$val = isset( $r['value'] ) ? (string) $r['value'] : '';
		switch ( $r['op'] ) {
			case 'empty':
				return $empty;
			case 'notempty':
				return ! $empty;
			case 'is':
				return in_array( $val, $arr, true );
			case 'isnot':
				return ! in_array( $val, $arr, true );
			case 'contains':
			case 'notcontains':
				$found = false;
				foreach ( $arr as $x ) {
					if ( '' === $val || false !== stripos( $x, $val ) ) {
						$found = true;
						break;
					}
				}
				return 'contains' === $r['op'] ? $found : ! $found;
		}
		return false;
	}

	/**
	 * Which fields are visible given raw values. A hidden field counts as empty
	 * when other fields depend on it. Three passes settle chained rules.
	 *
	 * @param array $fields Fields (steps excluded).
	 * @param array $raw    Values keyed by field id.
	 * @return array Map of field id => bool.
	 */
	public static function visibility( $fields, $raw ) {
		$vis = array();
		foreach ( $fields as $f ) {
			$vis[ $f['id'] ] = true;
		}
		for ( $i = 0; $i < 3; $i++ ) {
			$vals = array();
			foreach ( $raw as $id => $v ) {
				$vals[ $id ] = ! empty( $vis[ $id ] ) ? $v : '';
			}
			foreach ( $fields as $f ) {
				if ( ! empty( $f['logic'] ) ) {
					$vis[ $f['id'] ] = self::evaluate( $f['logic'], $vals );
				}
			}
		}
		return $vis;
	}
}

/**
 * Form storage and sanitisation. Builder JSON is untrusted input and is
 * whitelisted field by field before it is stored.
 */
class MAM_Forms {

	const TYPES    = array( 'text', 'email', 'phone', 'number', 'url', 'textarea', 'select', 'radio', 'checkbox', 'date', 'time', 'hidden', 'html', 'consent', 'file', 'step' );
	const RESERVED = array( 'all_fields', 'form_title', 'entry_id', 'site_name', 'entry_url', 'date', 'admin_email' );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mam_forms';
	}

	public static function default_settings() {
		return array(
			'submit_label'         => __( 'Send', 'membrayn-audience-manager' ),
			'confirmation_type'    => 'message',
			'confirmation_message' => __( 'Thank you. Your message has been received.', 'membrayn-audience-manager' ),
			'redirect_url'         => '',
			'captcha'              => 'none',
			'whatsapp_enabled'     => 0,
			'whatsapp_text'        => "Hello, I just sent a message through your website.\n\nName: {name}",
			'style'                => array(
				'primary'     => '#2563eb',
				'button_text' => '#ffffff',
				'text'        => '#1f2937',
				'background'  => '#ffffff',
				'border'      => '#d1d5db',
				'radius'      => 6,
				'font_size'   => 16,
			),
			'custom_css'           => '',
			'notifications'        => array(),
		);
	}

	public static function merge_settings( $s ) {
		$d     = self::default_settings();
		$style = array_merge( $d['style'], isset( $s['style'] ) && is_array( $s['style'] ) ? $s['style'] : array() );
		$out   = array_merge( $d, $s );
		$out['style'] = $style;
		if ( ! is_array( $out['notifications'] ) ) {
			$out['notifications'] = array();
		}
		return $out;
	}

	private static function hydrate( $row ) {
		if ( ! $row ) {
			return null;
		}
		$fields = json_decode( $row->fields ? $row->fields : '[]', true );
		$sets   = json_decode( $row->settings ? $row->settings : '{}', true );
		$row->fields   = is_array( $fields ) ? $fields : array();
		$row->settings = self::merge_settings( is_array( $sets ) ? $sets : array() );
		return $row;
	}

	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return self::hydrate( $row );
	}

	public static function all() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY updated_at DESC' ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	public static function count() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Insert ($id = 0) or update a form. All input is sanitised here.
	 *
	 * @return int Form id.
	 */
	public static function save( $id, $title, $status, $fields, $settings ) {
		global $wpdb;
		$fields   = self::sanitize_fields( $fields );
		$settings = self::sanitize_settings( $settings, $fields );
		$data     = array(
			'title'      => sanitize_text_field( $title ) ? sanitize_text_field( $title ) : __( 'Untitled form', 'membrayn-audience-manager' ),
			'status'     => 'draft' === $status ? 'draft' : 'active',
			'fields'     => MAM_Util::json( $fields ),
			'settings'   => MAM_Util::json( $settings ),
			'updated_at' => MAM_Util::now(),
		);
		if ( $id ) {
			$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
			return (int) $id;
		}
		$data['created_at'] = MAM_Util::now();
		$wpdb->insert( self::table(), $data );
		return (int) $wpdb->insert_id;
	}

	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => (int) $id ) );
	}

	public static function duplicate( $id ) {
		$f = self::get( $id );
		if ( ! $f ) {
			return 0;
		}
		/* translators: %s: form title */
		return self::save( 0, sprintf( __( '%s (copy)', 'membrayn-audience-manager' ), $f->title ), 'draft', $f->fields, $f->settings );
	}

	/** Default notifications for a new form. */
	public static function default_notifications() {
		return array(
			array(
				'id'       => 'n_admin',
				'name'     => __( 'Admin notification', 'membrayn-audience-manager' ),
				'enabled'  => 1,
				'to'       => get_option( 'admin_email' ),
				'reply_to' => '{email}',
				'subject'  => __( 'New submission: {form_title}', 'membrayn-audience-manager' ),
				'message'  => __( "You have a new submission.\n\n{all_fields}\n\nView it: {entry_url}", 'membrayn-audience-manager' ),
			),
			array(
				'id'       => 'n_customer',
				'name'     => __( 'Customer acknowledgement', 'membrayn-audience-manager' ),
				'enabled'  => 0,
				'to'       => '{email}',
				'reply_to' => get_option( 'admin_email' ),
				'subject'  => __( 'We received your message', 'membrayn-audience-manager' ),
				'message'  => __( "Hello {name},\n\nThank you for getting in touch. We have received your message and will respond shortly.\n\n{site_name}", 'membrayn-audience-manager' ),
			),
		);
	}

	/* ---------------------------------------------------------------- *
	 * Sanitisation
	 * ---------------------------------------------------------------- */

	public static function clean_id( $id ) {
		return preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $id ) );
	}

	private static function clean_key( $k ) {
		return str_replace( '-', '_', sanitize_key( (string) $k ) );
	}

	public static function sanitize_logic( $l ) {
		if ( ! is_array( $l ) || empty( $l['rules'] ) || ! is_array( $l['rules'] ) ) {
			return null;
		}
		$rules = array();
		foreach ( $l['rules'] as $r ) {
			if ( ! is_array( $r ) || empty( $r['field'] ) ) {
				continue;
			}
			$op      = ( isset( $r['op'] ) && in_array( $r['op'], MAM_Logic::ops(), true ) ) ? $r['op'] : 'is';
			$rules[] = array(
				'field' => self::clean_id( $r['field'] ),
				'op'    => $op,
				'value' => isset( $r['value'] ) && is_scalar( $r['value'] ) ? sanitize_text_field( (string) $r['value'] ) : '',
			);
		}
		if ( ! $rules ) {
			return null;
		}
		return array(
			'match' => ( isset( $l['match'] ) && 'any' === $l['match'] ) ? 'any' : 'all',
			'rules' => $rules,
		);
	}

	public static function sanitize_fields( $fields ) {
		$out  = array();
		$ids  = array();
		$keys = array();
		$str  = function ( $f, $k ) {
			return isset( $f[ $k ] ) && is_scalar( $f[ $k ] ) ? (string) $f[ $k ] : '';
		};

		foreach ( (array) $fields as $f ) {
			if ( ! is_array( $f ) ) {
				continue;
			}
			$type = in_array( $str( $f, 'type' ), self::TYPES, true ) ? $str( $f, 'type' ) : 'text';
			$id   = self::clean_id( $str( $f, 'id' ) );
			if ( '' === $id || isset( $ids[ $id ] ) ) {
				$id = 'f_' . strtolower( wp_generate_password( 6, false, false ) );
			}
			$ids[ $id ] = 1;

			$label = sanitize_text_field( $str( $f, 'label' ) );
			$key   = self::clean_key( $str( $f, 'key' ) );
			if ( '' === $key || in_array( $key, self::RESERVED, true ) ) {
				$key = self::clean_key( $label );
			}
			if ( '' === $key || in_array( $key, self::RESERVED, true ) ) {
				$key = $id;
			}
			$base = $key;
			$n    = 2;
			while ( isset( $keys[ $key ] ) ) {
				$key = $base . '_' . $n++;
			}
			$keys[ $key ] = 1;

			$width = (int) $str( $f, 'width' );
			$field = array(
				'id'          => $id,
				'type'        => $type,
				'label'       => $label,
				'key'         => $key,
				'required'    => ! empty( $f['required'] ) && ! in_array( $type, array( 'step', 'html', 'hidden' ), true ),
				'placeholder' => sanitize_text_field( $str( $f, 'placeholder' ) ),
				'help'        => sanitize_text_field( $str( $f, 'help' ) ),
				'default'     => sanitize_text_field( $str( $f, 'default' ) ),
				'width'       => in_array( $width, array( 25, 33, 50, 66, 100 ), true ) ? $width : 100,
				'options'     => array(),
				'multiple'    => 'select' === $type && ! empty( $f['multiple'] ),
				'content'     => '',
				'logic'       => self::sanitize_logic( isset( $f['logic'] ) ? $f['logic'] : null ),
			);

			if ( in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ) {
				$opts = isset( $f['options'] ) && is_array( $f['options'] ) ? $f['options'] : array();
				foreach ( $opts as $o ) {
					$o = sanitize_text_field( is_scalar( $o ) ? (string) $o : '' );
					if ( '' !== $o && ! in_array( $o, $field['options'], true ) ) {
						$field['options'][] = $o;
					}
				}
			}
			if ( 'file' === $type ) {
				$field['extensions'] = MAM_Uploads::clean_extensions( $str( $f, 'extensions' ) );
				$field['max_mb']     = max( 1, min( 25, isset( $f['max_mb'] ) ? (int) $f['max_mb'] : 5 ) );
			}
			if ( in_array( $type, array( 'html', 'consent' ), true ) ) {
				$field['content'] = wp_kses_post( $str( $f, 'content' ) );
			}
			$out[] = $field;
		}
		return $out;
	}

	public static function sanitize_settings( $s, $fields = array() ) {
		$s = is_array( $s ) ? $s : array();
		$d = self::default_settings();
		$st = isset( $s['style'] ) && is_array( $s['style'] ) ? $s['style'] : array();

		$style = array();
		foreach ( array( 'primary', 'button_text', 'text', 'background', 'border' ) as $c ) {
			$color         = isset( $st[ $c ] ) && is_string( $st[ $c ] ) ? sanitize_hex_color( $st[ $c ] ) : '';
			$style[ $c ]   = $color ? $color : $d['style'][ $c ];
		}
		$style['radius']    = isset( $st['radius'] ) ? max( 0, min( 40, (int) $st['radius'] ) ) : $d['style']['radius'];
		$style['font_size'] = isset( $st['font_size'] ) ? max( 12, min( 24, (int) $st['font_size'] ) ) : $d['style']['font_size'];

		$notes = array();
		$in    = isset( $s['notifications'] ) && is_array( $s['notifications'] ) ? $s['notifications'] : array();
		foreach ( $in as $n ) {
			if ( ! is_array( $n ) ) {
				continue;
			}
			$g       = function ( $k ) use ( $n ) {
				return isset( $n[ $k ] ) && is_scalar( $n[ $k ] ) ? (string) $n[ $k ] : '';
			};
			$nid     = self::clean_id( $g( 'id' ) );
			$notes[] = array(
				'id'       => '' !== $nid ? $nid : 'n_' . strtolower( wp_generate_password( 6, false, false ) ),
				'name'     => sanitize_text_field( $g( 'name' ) ),
				'enabled'  => empty( $n['enabled'] ) ? 0 : 1,
				'to'       => sanitize_text_field( $g( 'to' ) ),
				'reply_to' => sanitize_text_field( $g( 'reply_to' ) ),
				'subject'  => sanitize_text_field( $g( 'subject' ) ),
				'message'  => sanitize_textarea_field( $g( 'message' ) ),
				'logic'    => self::sanitize_logic( isset( $n['logic'] ) ? $n['logic'] : null ),
			);
		}

		return array(
			'submit_label'         => sanitize_text_field( isset( $s['submit_label'] ) ? (string) $s['submit_label'] : $d['submit_label'] ),
			'confirmation_type'    => ( isset( $s['confirmation_type'] ) && 'redirect' === $s['confirmation_type'] ) ? 'redirect' : 'message',
			'confirmation_message' => wp_kses_post( isset( $s['confirmation_message'] ) ? (string) $s['confirmation_message'] : $d['confirmation_message'] ),
			'redirect_url'         => esc_url_raw( isset( $s['redirect_url'] ) ? (string) $s['redirect_url'] : '' ),
			'captcha'              => ( isset( $s['captcha'] ) && is_string( $s['captcha'] ) && MAM_Captcha::valid( $s['captcha'] ) ) ? $s['captcha'] : 'none',
			'whatsapp_enabled'     => empty( $s['whatsapp_enabled'] ) ? 0 : 1,
			'whatsapp_text'        => mb_substr( sanitize_textarea_field( isset( $s['whatsapp_text'] ) && is_scalar( $s['whatsapp_text'] ) ? (string) $s['whatsapp_text'] : $d['whatsapp_text'] ), 0, 1000 ),
			'style'                => $style,
			'custom_css'           => wp_strip_all_tags( isset( $s['custom_css'] ) ? (string) $s['custom_css'] : '' ),
			'notifications'        => $notes,
		);
	}
}
