<?php
defined( 'ABSPATH' ) || exit;

/**
 * Public submission endpoint: POST /wp-json/mam/v1/forms/{id}/submit
 *
 * Everything is validated server-side, including conditional logic. The
 * front-end script is a convenience, never trusted.
 */
class MAM_Submission {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			'mam/v1',
			'/forms/(?P<id>\d+)/submit',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				// Public by design: anyone can submit a form. Protected by honeypot, timing, rate limit and CAPTCHA.
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function handle( $request ) {
		global $wpdb;

		$form = MAM_Forms::get( (int) $request['id'] );
		if ( ! $form ) {
			return new WP_Error( 'mam_not_found', __( 'Form not found.', 'membrayn-audience-manager' ), array( 'status' => 404 ) );
		}
		$files = $request->get_file_params();
		$p     = null;
		$raw_p = $request->get_param( 'payload' ); // Multipart (file) submissions carry their JSON here.
		if ( is_string( $raw_p ) ) {
			$d = json_decode( $raw_p, true );
			$p = is_array( $d ) ? $d : null;
		}
		if ( ! is_array( $p ) ) {
			$p = $request->get_json_params();
		}
		if ( ! is_array( $p ) ) {
			$p = $request->get_params();
		}
		$preview = ! empty( $p['preview'] ) && MAM_Util::can( 'mam_manage_forms' );
		if ( 'active' !== $form->status && ! $preview ) {
			return new WP_Error( 'mam_not_found', __( 'Form not found.', 'membrayn-audience-manager' ), array( 'status' => 404 ) );
		}

		if ( ! $preview ) {
			// Honeypot: pretend success so bots learn nothing.
			if ( ! empty( $p['mam_hp'] ) ) {
				return rest_ensure_response( self::confirmation( $form, array() ) );
			}
			// Timing: the script reports how long the form was open.
			if ( ! isset( $p['elapsed'] ) || (int) $p['elapsed'] < 1500 ) {
				return new WP_Error( 'mam_too_fast', __( 'Please take a moment to complete the form and try again.', 'membrayn-audience-manager' ), array( 'status' => 429 ) );
			}
			// Rate limit per IP.
			$limit = (int) MAM_Settings::get( 'rate_limit' );
			if ( $limit > 0 ) {
				$key = 'mam_rl_' . md5( MAM_Util::ip() );
				$n   = (int) get_transient( $key );
				if ( $n >= $limit ) {
					return new WP_Error( 'mam_rate', __( 'Too many submissions. Please try again later.', 'membrayn-audience-manager' ), array( 'status' => 429 ) );
				}
				set_transient( $key, $n + 1, HOUR_IN_SECONDS );
			}
			// CAPTCHA (skipped when the chosen provider has no keys saved).
			$prov = $form->settings['captcha'];
			if ( 'none' !== $prov && MAM_Captcha::ready( $prov ) && ! MAM_Captcha::verify( $prov, isset( $p['captcha'] ) ? sanitize_text_field( (string) $p['captcha'] ) : '' ) ) {
				return new WP_Error( 'mam_captcha', __( 'Please complete the spam check and try again.', 'membrayn-audience-manager' ), array( 'status' => 422 ) );
			}
		}

		$input  = isset( $p['fields'] ) && is_array( $p['fields'] ) ? $p['fields'] : array();
		$result = self::validate( $form, $input, is_array( $files ) ? $files : array() );
		if ( $result['errors'] ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => __( 'Please correct the highlighted fields.', 'membrayn-audience-manager' ),
					'errors'  => $result['errors'],
				),
				422
			);
		}

		if ( $preview ) {
			$resp            = self::confirmation( $form, $result['by_key'] );
			$resp['preview'] = true;
			return rest_ensure_response( $resp );
		}

		// Move uploads only now that everything has validated.
		$stored = array();
		foreach ( $result['rows'] as $i => $row ) {
			if ( isset( $result['uploads'][ $row['id'] ] ) ) {
				$rec = MAM_Uploads::store( $result['uploads'][ $row['id'] ] );
				if ( ! $rec ) {
					MAM_Uploads::delete_rows_files( $stored );
					return new WP_Error( 'mam_upload', __( 'Your file could not be saved. Please try again.', 'membrayn-audience-manager' ), array( 'status' => 500 ) );
				}
				$result['rows'][ $i ]['file'] = $rec;
				$stored[]                     = $result['rows'][ $i ];
			}
		}

		// Contact (deduplicated by email).
		$contact_id = 0;
		if ( $result['email'] ) {
			$contact_id = MAM_Contacts::upsert( $result['email'], $result['name'], $result['phone'] );
		}

		$meta = array(
			'url' => isset( $p['url'] ) && is_string( $p['url'] ) ? esc_url_raw( $p['url'] ) : '',
			'ua'  => isset( $_SERVER['HTTP_USER_AGENT'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '',
			'ip'  => MAM_Settings::get( 'store_ip' ) && MAM_Util::ip() ? wp_privacy_anonymize_ip( MAM_Util::ip() ) : '',
		);

		$ok = $wpdb->insert(
			$wpdb->prefix . 'mam_entries',
			array(
				'form_id'    => (int) $form->id,
				'contact_id' => (int) $contact_id,
				'status'     => 'new',
				'data'       => MAM_Util::json( $result['rows'] ),
				'meta'       => MAM_Util::json( $meta ),
				'created_at' => MAM_Util::now(),
			)
		);
		if ( ! $ok ) {
			MAM_Uploads::delete_rows_files( $stored );
			return new WP_Error( 'mam_save', __( 'Your submission could not be saved. Please try again.', 'membrayn-audience-manager' ), array( 'status' => 500 ) );
		}
		$entry_id = (int) $wpdb->insert_id;

		/* translators: %s: form title */
		MAM_Activity::add( 'entry', sprintf( __( 'Submitted "%s"', 'membrayn-audience-manager' ), $form->title ), $contact_id, $entry_id );

		MAM_Events::dispatch(
			'entry.created',
			array(
				'entry_id'   => $entry_id,
				'contact_id' => $contact_id,
				'form'       => $form,
				'rows'       => $result['rows'],
				'values'     => $result['by_id'],
				'keys'       => $result['by_key'],
			)
		);

		return rest_ensure_response( self::confirmation( $form, $result['by_key'] ) );
	}

	/** Confirmation payload. Merge tags are escaped. */
	private static function confirmation( $form, $by_key ) {
		$s = $form->settings;
		if ( 'redirect' === $s['confirmation_type'] && $s['redirect_url'] ) {
			return array( 'success' => true, 'type' => 'redirect', 'redirect' => $s['redirect_url'] );
		}
		$map = array();
		foreach ( $by_key as $k => $v ) {
			$map[ $k ] = esc_html( MAM_Util::flat( $v ) );
		}
		$out = array(
			'success' => true,
			'type'    => 'message',
			'message' => wp_kses_post( MAM_Util::merge( $s['confirmation_message'], $map ) ),
		);
		$wa = self::whatsapp_url( $s, $by_key );
		if ( '' !== $wa ) {
			$out['whatsapp'] = $wa;
		}
		return $out;
	}

	/**
	 * Build a wa.me click-to-chat link carrying a prefilled message, or '' when
	 * WhatsApp is off or no number is set. The visitor sends the message themselves.
	 */
	public static function whatsapp_url( $settings, $by_key, $number = null ) {
		if ( empty( $settings['whatsapp_enabled'] ) ) {
			return '';
		}
		$number = null === $number ? (string) MAM_Settings::get( 'whatsapp_number' ) : $number;
		$number = preg_replace( '/\D/', '', $number );
		if ( strlen( $number ) < 7 || strlen( $number ) > 15 ) {
			return '';
		}
		$plain = array();
		foreach ( $by_key as $k => $v ) {
			$plain[ $k ] = MAM_Util::flat( $v );
		}
		$text = trim( MAM_Util::merge( (string) $settings['whatsapp_text'], $plain ) );
		return 'https://wa.me/' . $number . ( '' !== $text ? '?text=' . rawurlencode( $text ) : '' );
	}

	/**
	 * Validate and sanitise submitted values against the form definition.
	 *
	 * @return array errors (key => message), rows, by_id, by_key, email, name, phone.
	 */
	public static function validate( $form, $input, $files = array() ) {
		$all = array();
		foreach ( $form->fields as $f ) {
			if ( 'step' !== $f['type'] ) {
				$all[] = $f;
			}
		}

		// Raw values by field id.
		$raw = array();
		foreach ( $all as $f ) {
			if ( 'html' === $f['type'] ) {
				continue;
			}
			if ( 'file' === $f['type'] ) {
				$up               = isset( $files[ 'mamfile_' . $f['key'] ] ) ? $files[ 'mamfile_' . $f['key'] ] : null;
				$raw[ $f['id'] ] = ( is_array( $up ) && isset( $up['error'], $up['name'] ) && UPLOAD_ERR_NO_FILE !== (int) $up['error'] ) ? (string) $up['name'] : '';
				continue;
			}
			$v = isset( $input[ $f['key'] ] ) ? $input[ $f['key'] ] : '';
			if ( is_array( $v ) ) {
				$c = array();
				foreach ( $v as $x ) {
					if ( is_scalar( $x ) ) {
						$c[] = (string) $x;
					}
				}
				$v = $c;
			} elseif ( is_scalar( $v ) ) {
				$v = (string) $v;
			} else {
				$v = '';
			}
			$raw[ $f['id'] ] = $v;
		}

		$vis    = MAM_Logic::visibility( $all, $raw );
		$out    = array(
			'errors' => array(),
			'rows'   => array(),
			'by_id'  => array(),
			'by_key' => array(),
			'email'  => '',
			'name'   => '',
			'phone'  => '',
			'uploads' => array(),
		);
		$first  = '';
		$last   = '';

		foreach ( $all as $f ) {
			if ( 'html' === $f['type'] || empty( $vis[ $f['id'] ] ) ) {
				continue;
			}
			if ( 'file' === $f['type'] ) {
				$up  = isset( $files[ 'mamfile_' . $f['key'] ] ) ? $files[ 'mamfile_' . $f['key'] ] : null;
				$val = '';
				if ( '' === $raw[ $f['id'] ] ) {
					$err = ! empty( $f['required'] ) ? __( 'This field is required.', 'membrayn-audience-manager' ) : '';
				} else {
					$err = MAM_Uploads::check( $f, $up );
					if ( '' === $err ) {
						$val                         = sanitize_file_name( (string) $up['name'] );
						$out['uploads'][ $f['id'] ] = $up;
					}
				}
			} else {
				$err = '';
				$val = self::clean_value( $f, $raw[ $f['id'] ], $err );
			}
			if ( '' !== $err ) {
				$out['errors'][ $f['key'] ] = $err;
				continue;
			}
			$out['rows'][]              = array(
				'id'    => $f['id'],
				'key'   => $f['key'],
				'label' => $f['label'],
				'type'  => $f['type'],
				'value' => $val,
			);
			$out['by_id'][ $f['id'] ]   = $val;
			$out['by_key'][ $f['key'] ] = $val;

			if ( '' === $out['email'] && 'email' === $f['type'] && is_string( $val ) && is_email( $val ) ) {
				$out['email'] = $val;
			}
			if ( '' === $out['phone'] && 'phone' === $f['type'] && is_string( $val ) ) {
				$out['phone'] = $val;
			}
			if ( '' === $out['name'] && 'text' === $f['type'] && in_array( $f['key'], array( 'name', 'full_name', 'your_name' ), true ) ) {
				$out['name'] = (string) $val;
			}
			if ( 'text' === $f['type'] && 'first_name' === $f['key'] ) {
				$first = (string) $val;
			}
			if ( 'text' === $f['type'] && 'last_name' === $f['key'] ) {
				$last = (string) $val;
			}
		}
		if ( '' === $out['name'] && ( '' !== $first || '' !== $last ) ) {
			$out['name'] = trim( $first . ' ' . $last );
		}
		return $out;
	}

	/**
	 * Sanitise one value. Sets $err when invalid or when required and empty.
	 *
	 * @return string|array
	 */
	public static function clean_value( $f, $v, &$err ) {
		$err      = '';
		$type     = $f['type'];
		$required = ! empty( $f['required'] );
		$msg_req  = __( 'This field is required.', 'membrayn-audience-manager' );

		// Multi-value fields.
		if ( 'checkbox' === $type || ( 'select' === $type && ! empty( $f['multiple'] ) ) ) {
			$arr   = is_array( $v ) ? $v : ( '' === $v ? array() : array( $v ) );
			$clean = array();
			foreach ( $arr as $x ) {
				$x = sanitize_text_field( (string) $x );
				if ( '' === $x ) {
					continue;
				}
				if ( ! in_array( $x, $f['options'], true ) ) {
					$err = __( 'Please choose a valid option.', 'membrayn-audience-manager' );
					return array();
				}
				$clean[] = $x;
			}
			if ( $required && ! $clean ) {
				$err = $msg_req;
			}
			return $clean;
		}

		if ( is_array( $v ) ) {
			$v = '';
		}
		$v = (string) $v;

		switch ( $type ) {
			case 'textarea':
				$v = mb_substr( sanitize_textarea_field( $v ), 0, 5000 );
				break;
			case 'email':
				$v = sanitize_email( $v );
				break;
			case 'url':
				$v = esc_url_raw( trim( $v ) );
				break;
			case 'phone':
				$v = trim( preg_replace( '/[^0-9+\-\s().]/', '', $v ) );
				break;
			case 'consent':
				$v = ( '' !== $v && '0' !== $v && 'false' !== $v ) ? 'yes' : '';
				break;
			default:
				$v = mb_substr( sanitize_text_field( $v ), 0, 500 );
		}

		if ( '' === $v ) {
			if ( $required ) {
				$err = $msg_req;
			}
			return '';
		}

		switch ( $type ) {
			case 'email':
				if ( ! is_email( $v ) ) {
					$err = __( 'Please enter a valid email address.', 'membrayn-audience-manager' );
				}
				break;
			case 'url':
				if ( ! filter_var( $v, FILTER_VALIDATE_URL ) ) {
					$err = __( 'Please enter a valid URL.', 'membrayn-audience-manager' );
				}
				break;
			case 'number':
				if ( ! is_numeric( $v ) ) {
					$err = __( 'Please enter a valid number.', 'membrayn-audience-manager' );
				}
				break;
			case 'phone':
				$digits = strlen( preg_replace( '/\D/', '', $v ) );
				if ( $digits < 6 || $digits > 15 ) {
					$err = __( 'Please enter a valid phone number.', 'membrayn-audience-manager' );
				}
				break;
			case 'date':
				$d = DateTime::createFromFormat( '!Y-m-d', $v );
				if ( ! $d || $d->format( 'Y-m-d' ) !== $v ) {
					$err = __( 'Please enter a valid date.', 'membrayn-audience-manager' );
				}
				break;
			case 'time':
				if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $v ) ) {
					$err = __( 'Please enter a valid time.', 'membrayn-audience-manager' );
				}
				break;
			case 'select':
			case 'radio':
				if ( ! in_array( $v, $f['options'], true ) ) {
					$err = __( 'Please choose a valid option.', 'membrayn-audience-manager' );
				}
				break;
		}
		return $v;
	}
}
