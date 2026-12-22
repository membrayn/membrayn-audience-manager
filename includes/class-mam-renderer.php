<?php
defined( 'ABSPATH' ) || exit;

/**
 * Front-end form output. Assets load only on pages that actually render a form.
 */
class MAM_Renderer {

	private static $instances = 0;
	private static $localized = false;

	public static function init() {
		add_shortcode( 'membrayn_form', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'membrayn_whatsapp', array( __CLASS__, 'whatsapp_shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'block_editor_assets' ) );
	}

	public static function register_assets() {
		wp_register_style( 'mam-front', MAM_URL . 'assets/css/front.css', array(), MAM_VERSION );
		wp_register_script( 'mam-front', MAM_URL . 'assets/js/front.js', array(), MAM_VERSION, true );
	}

	public static function shortcode( $atts ) {
		$a = shortcode_atts( array( 'id' => 0 ), $atts, 'membrayn_form' );
		return self::render( (int) $a['id'] );
	}

	/**
	 * [membrayn_whatsapp text="Hello" label="Chat on WhatsApp"] renders a click-to-chat button
	 * using the number saved in Settings.
	 */
	public static function whatsapp_shortcode( $atts ) {
		$a      = shortcode_atts( array( 'text' => '', 'label' => __( 'Chat on WhatsApp', 'membrayn-audience-manager' ) ), $atts, 'membrayn_whatsapp' );
		$number = preg_replace( '/\D/', '', (string) MAM_Settings::get( 'whatsapp_number' ) );
		if ( strlen( $number ) < 7 ) {
			return '';
		}
		wp_enqueue_style( 'mam-front' );
		$url = 'https://wa.me/' . $number . ( '' !== $a['text'] ? '?text=' . rawurlencode( $a['text'] ) : '' );
		return '<a class="mam-btn mam-wa" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $a['label'] ) . '</a>';
	}

	/* ---------------------------- Gutenberg block ---------------------------- */

	public static function register_block() {
		register_block_type(
			'membrayn/form',
			array(
				'attributes'      => array(
					'formId' => array(
						'type'    => 'number',
						'default' => 0,
					),
				),
				'render_callback' => function ( $attrs ) {
					return self::render( isset( $attrs['formId'] ) ? (int) $attrs['formId'] : 0 );
				},
			)
		);
	}

	public static function block_editor_assets() {
		wp_enqueue_script(
			'mam-block',
			MAM_URL . 'assets/js/block.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-i18n' ),
			MAM_VERSION,
			true
		);
		$list = array();
		foreach ( MAM_Forms::all() as $f ) {
			$list[] = array(
				'value' => (int) $f->id,
				'label' => $f->title,
			);
		}
		wp_add_inline_script( 'mam-block', 'window.MAM_BLOCK = ' . wp_json_encode( array( 'forms' => $list ) ) . ';', 'before' );
	}

	/* ------------------------------- Rendering ------------------------------- */

	/**
	 * @param int  $id      Form id.
	 * @param bool $preview Admin preview: submissions are validated but not saved.
	 * @return string HTML (escaped internally).
	 */
	public static function render( $id, $preview = false ) {
		$form = MAM_Forms::get( (int) $id );
		if ( ! $form || ( 'active' !== $form->status && ! $preview ) ) {
			if ( current_user_can( 'edit_posts' ) ) {
				return '<p class="mam-notice">' . esc_html__( 'This Membrayn form was not found or is not active.', 'membrayn-audience-manager' ) . '</p>';
			}
			return '';
		}

		wp_enqueue_style( 'mam-front' );
		wp_enqueue_script( 'mam-front' );
		if ( ! self::$localized ) {
			self::$localized = true;
			$data = array(
				'rest' => esc_url_raw( rest_url( 'mam/v1/' ) ),
				'i18n' => array(
					'required' => __( 'This field is required.', 'membrayn-audience-manager' ),
					'email'    => __( 'Please enter a valid email address.', 'membrayn-audience-manager' ),
					'url'      => __( 'Please enter a valid URL starting with http:// or https://.', 'membrayn-audience-manager' ),
					'number'   => __( 'Please enter a valid number.', 'membrayn-audience-manager' ),
					'phone'    => __( 'Please enter a valid phone number.', 'membrayn-audience-manager' ),
					'sending'  => __( 'Sending…', 'membrayn-audience-manager' ),
					'error'    => __( 'Something went wrong. Please try again.', 'membrayn-audience-manager' ),
					'fix'      => __( 'Please correct the highlighted fields.', 'membrayn-audience-manager' ),
					'preview'  => __( 'Preview only: this submission was not saved.', 'membrayn-audience-manager' ),
					'whatsapp' => __( 'Send details on WhatsApp', 'membrayn-audience-manager' ),
					'fileSize' => __( 'This file is too large.', 'membrayn-audience-manager' ),
					'fileType' => __( 'This file type is not allowed.', 'membrayn-audience-manager' ),
				),
			);
			if ( $preview && MAM_Util::can( 'mam_manage_forms' ) ) {
				$data['nonce'] = wp_create_nonce( 'wp_rest' );
			}
			wp_localize_script( 'mam-front', 'MAM_FRONT', $data );
		}

		$uid = $form->id . '-' . ( ++self::$instances );
		$s   = $form->settings;
		$st  = $s['style'];

		// Split fields into steps.
		$steps = array( array( 'title' => '', 'fields' => array() ) );
		foreach ( $form->fields as $f ) {
			if ( 'step' === $f['type'] ) {
				$i = count( $steps ) - 1;
				if ( empty( $steps[ $i ]['fields'] ) ) {
					$steps[ $i ]['title'] = $f['label'];
				} else {
					$steps[] = array( 'title' => $f['label'], 'fields' => array() );
				}
				continue;
			}
			$steps[ count( $steps ) - 1 ]['fields'][] = $f;
		}

		$logic = array();
		foreach ( $form->fields as $f ) {
			if ( ! empty( $f['logic'] ) ) {
				$logic[] = array( 'id' => $f['id'], 'logic' => $f['logic'] );
			}
		}
		$captcha  = ( 'none' !== $s['captcha'] && MAM_Captcha::ready( $s['captcha'] ) );
		$cfg      = array(
			'formId'  => (int) $form->id,
			'logic'   => $logic,
			'captcha' => $captcha ? $s['captcha'] : '',
			'siteKey' => $captcha ? MAM_Captcha::site_key( $s['captcha'] ) : '',
			'preview' => (bool) $preview,
		);
		$style    = sprintf(
			'--mam-primary:%s;--mam-btn-text:%s;--mam-text:%s;--mam-bg:%s;--mam-border:%s;--mam-radius:%dpx;--mam-font:%dpx;',
			$st['primary'],
			$st['button_text'],
			$st['text'],
			$st['background'],
			$st['border'],
			(int) $st['radius'],
			(int) $st['font_size']
		);
		$multi    = count( $steps ) > 1;
		$last     = count( $steps ) - 1;

		$h  = '';
		if ( '' !== $s['custom_css'] ) {
			$h .= '<style>' . $s['custom_css'] . '</style>'; // Stripped of tags on save.
		}
		$h .= '<div class="mam-form-wrap mam-form-' . (int) $form->id . '" id="mam-form-' . esc_attr( $uid ) . '" style="' . esc_attr( $style ) . '">';
		$h .= '<form class="mam-form" method="post" novalidate data-config="' . esc_attr( wp_json_encode( $cfg ) ) . '">';

		if ( $multi ) {
			$h .= '<ol class="mam-steps-nav">';
			foreach ( $steps as $i => $step ) {
				/* translators: %d: step number */
				$t  = '' !== $step['title'] ? $step['title'] : sprintf( __( 'Step %d', 'membrayn-audience-manager' ), $i + 1 );
				$h .= '<li class="' . ( 0 === $i ? 'is-active' : '' ) . '"><span class="mam-step-num">' . (int) ( $i + 1 ) . '</span> <span class="mam-step-title">' . esc_html( $t ) . '</span></li>';
			}
			$h .= '</ol>';
		}

		foreach ( $steps as $i => $step ) {
			$h .= '<div class="mam-step" data-step="' . (int) $i . '"' . ( 0 === $i ? '' : ' hidden' ) . '><div class="mam-grid">';
			foreach ( $step['fields'] as $f ) {
				$h .= self::field_html( $f, $uid );
			}
			$h .= '</div>';

			if ( $i === $last ) {
				$h .= '<div class="mam-hp" aria-hidden="true"><label>' . esc_html__( 'Leave this field empty', 'membrayn-audience-manager' ) . '<input type="text" name="mam_hp" tabindex="-1" autocomplete="off"></label></div>';
				if ( $captcha ) {
					$h .= '<div class="mam-captcha"></div>';
				}
			}

			$h .= '<div class="mam-actions">';
			if ( $i > 0 ) {
				$h .= '<button type="button" class="mam-btn mam-btn-secondary mam-prev">' . esc_html__( 'Back', 'membrayn-audience-manager' ) . '</button>';
			}
			if ( $i < $last ) {
				$h .= '<button type="button" class="mam-btn mam-next">' . esc_html__( 'Next', 'membrayn-audience-manager' ) . '</button>';
			} else {
				$h .= '<button type="submit" class="mam-btn mam-submit">' . esc_html( $s['submit_label'] ) . '</button>';
			}
			$h .= '</div></div>';
		}

		$h .= '<div class="mam-message" role="status" aria-live="polite"></div>';
		$h .= '<noscript><p class="mam-notice">' . esc_html__( 'Please enable JavaScript to submit this form.', 'membrayn-audience-manager' ) . '</p></noscript>';
		$h .= '</form></div>';
		return $h;
	}

	private static function field_html( $f, $uid ) {
		$fid    = 'mam-' . $uid . '-' . $f['id'];
		$name   = $f['key'];
		$type   = $f['type'];
		$req    = ! empty( $f['required'] );
		$width  = (int) $f['width'];
		$label  = esc_html( $f['label'] );
		$star   = $req ? ' <span class="mam-req" aria-hidden="true">*</span>' : '';
		$descr  = '';
		$attrs  = ( $req ? ' required aria-required="true"' : '' ) . ' aria-describedby="' . esc_attr( $fid . '-err' ) . '"';
		$help   = '' !== $f['help'] ? '<div class="mam-help" id="' . esc_attr( $fid . '-help' ) . '">' . esc_html( $f['help'] ) . '</div>' : '';
		$err    = '<div class="mam-error" id="' . esc_attr( $fid . '-err' ) . '" role="alert"></div>';
		$wrapper = '<div class="mam-field mam-w-' . $width . '" data-field-id="' . esc_attr( $f['id'] ) . '" data-key="' . esc_attr( $name ) . '" data-type="' . esc_attr( $type ) . '"' . ( $req ? ' data-required="1"' : '' ) . '>';

		switch ( $type ) {
			case 'html':
				return $wrapper . '<div class="mam-html">' . wp_kses_post( $f['content'] ) . '</div></div>';

			case 'hidden':
				return $wrapper . '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $f['default'] ) . '"></div>';

			case 'textarea':
				return $wrapper . '<label class="mam-label" for="' . esc_attr( $fid ) . '">' . $label . $star . '</label>'
					. '<textarea class="mam-input" id="' . esc_attr( $fid ) . '" name="' . esc_attr( $name ) . '" rows="5" placeholder="' . esc_attr( $f['placeholder'] ) . '"' . $attrs . '>' . esc_textarea( $f['default'] ) . '</textarea>'
					. $help . $err . '</div>';

			case 'select':
				$o = '';
				if ( empty( $f['multiple'] ) ) {
					$o .= '<option value="">' . esc_html( '' !== $f['placeholder'] ? $f['placeholder'] : __( 'Select…', 'membrayn-audience-manager' ) ) . '</option>';
				}
				foreach ( $f['options'] as $opt ) {
					$o .= '<option value="' . esc_attr( $opt ) . '"' . selected( $f['default'], $opt, false ) . '>' . esc_html( $opt ) . '</option>';
				}
				return $wrapper . '<label class="mam-label" for="' . esc_attr( $fid ) . '">' . $label . $star . '</label>'
					. '<select class="mam-input" id="' . esc_attr( $fid ) . '" name="' . esc_attr( $name ) . '"' . ( ! empty( $f['multiple'] ) ? ' multiple' : '' ) . $attrs . '>' . $o . '</select>'
					. $help . $err . '</div>';

			case 'radio':
			case 'checkbox':
				$o = '';
				foreach ( $f['options'] as $i => $opt ) {
					$oid = $fid . '-' . $i;
					$o  .= '<label class="mam-choice" for="' . esc_attr( $oid ) . '"><input type="' . esc_attr( $type ) . '" id="' . esc_attr( $oid ) . '" name="' . esc_attr( $name ) . ( 'checkbox' === $type ? '[]' : '' ) . '" value="' . esc_attr( $opt ) . '"' . checked( $f['default'], $opt, false ) . '> <span>' . esc_html( $opt ) . '</span></label>';
				}
				return $wrapper . '<fieldset class="mam-group"' . ( $req ? ' aria-required="true"' : '' ) . ' aria-describedby="' . esc_attr( $fid . '-err' ) . '"><legend class="mam-label">' . $label . $star . '</legend>' . $o . '</fieldset>' . $help . $err . '</div>';

			case 'file':
				$exts = explode( ',', MAM_Uploads::clean_extensions( isset( $f['extensions'] ) ? $f['extensions'] : '' ) );
				$mb   = max( 1, min( 25, isset( $f['max_mb'] ) ? (int) $f['max_mb'] : 5 ) );
				$wrap = substr( $wrapper, 0, -1 ) . ' data-ext="' . esc_attr( implode( ',', $exts ) ) . '" data-max-mb="' . (int) $mb . '">';
				/* translators: 1: allowed extensions, 2: size in MB */
				$hint = sprintf( __( 'Allowed: %1$s. Maximum %2$d MB.', 'membrayn-audience-manager' ), implode( ', ', $exts ), $mb );
				return $wrap . '<label class="mam-label" for="' . esc_attr( $fid ) . '">' . $label . $star . '</label>'
					. '<input class="mam-input" type="file" id="' . esc_attr( $fid ) . '" name="' . esc_attr( $name ) . '" accept="' . esc_attr( '.' . implode( ',.', $exts ) ) . '"' . $attrs . '>'
					. '<div class="mam-help">' . esc_html( $hint ) . '</div>' . $help . $err . '</div>';

			case 'consent':
				$text = '' !== $f['content'] ? $f['content'] : esc_html__( 'I agree to the privacy policy.', 'membrayn-audience-manager' );
				$pu   = MAM_Settings::get( 'privacy_url' );
				if ( $pu ) {
					$text .= ' <a href="' . esc_url( $pu ) . '" target="_blank" rel="noopener">' . esc_html__( 'Privacy notice', 'membrayn-audience-manager' ) . '</a>';
				}
				return $wrapper . '<label class="mam-choice" for="' . esc_attr( $fid ) . '"><input type="checkbox" id="' . esc_attr( $fid ) . '" name="' . esc_attr( $name ) . '" value="yes"' . $attrs . '> <span>' . wp_kses_post( $text ) . $star . '</span></label>' . $help . $err . '</div>';
		}

		// Single-line inputs.
		$map  = array(
			'text'   => 'text',
			'email'  => 'email',
			'phone'  => 'tel',
			'number' => 'number',
			'url'    => 'url',
			'date'   => 'date',
			'time'   => 'time',
		);
		$auto = array(
			'email' => 'email',
			'phone' => 'tel',
			'url'   => 'url',
		);
		$ac   = isset( $auto[ $type ] ) ? ' autocomplete="' . $auto[ $type ] . '"' : ( 'name' === $name ? ' autocomplete="name"' : '' );
		$step = 'number' === $type ? ' step="any"' : '';
		return $wrapper . '<label class="mam-label" for="' . esc_attr( $fid ) . '">' . $label . $star . '</label>'
			. '<input class="mam-input" type="' . esc_attr( isset( $map[ $type ] ) ? $map[ $type ] : 'text' ) . '" id="' . esc_attr( $fid ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $f['default'] ) . '" placeholder="' . esc_attr( $f['placeholder'] ) . '"' . $ac . $step . $attrs . '>'
			. $help . $err . '</div>';
	}
}
