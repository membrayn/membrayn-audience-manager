<?php
defined( 'ABSPATH' ) || exit;

/**
 * CAPTCHA providers. Keys are saved under Settings; each form picks one provider.
 * A provider with missing keys is treated as off, never as a reason to block submissions.
 */
class MAM_Captcha {

	public static function providers() {
		return array(
			'turnstile' => array(
				'label'  => 'Cloudflare Turnstile',
				'verify' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			),
			'recaptcha' => array(
				'label'  => 'Google reCAPTCHA v2 (checkbox)',
				'verify' => 'https://www.google.com/recaptcha/api/siteverify',
			),
			'hcaptcha'  => array(
				'label'  => 'hCaptcha',
				'verify' => 'https://api.hcaptcha.com/siteverify',
			),
		);
	}

	public static function valid( $provider ) {
		return isset( self::providers()[ $provider ] );
	}

	public static function site_key( $provider ) {
		return (string) MAM_Settings::get( $provider . '_site', '' );
	}

	public static function secret( $provider ) {
		return MAM_Settings::secret( $provider . '_secret' );
	}

	/** True when the provider exists and both keys are saved. */
	public static function ready( $provider ) {
		return self::valid( $provider ) && '' !== self::site_key( $provider ) && '' !== self::secret( $provider );
	}

	/** Map of provider => ready, for the builder and status page. */
	public static function status() {
		$out = array();
		foreach ( array_keys( self::providers() ) as $p ) {
			$out[ $p ] = self::ready( $p );
		}
		return $out;
	}

	public static function verify( $provider, $token ) {
		if ( ! self::ready( $provider ) || '' === $token ) {
			return false;
		}
		$res = wp_remote_post(
			self::providers()[ $provider ]['verify'],
			array(
				'timeout' => 10,
				'body'    => array(
					'secret'   => self::secret( $provider ),
					'response' => $token,
					'remoteip' => MAM_Util::ip(),
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			MAM_Log::add( 'warning', 'CAPTCHA verification request failed: ' . $res->get_error_message() );
			return false;
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		return is_array( $body ) && ! empty( $body['success'] );
	}
}
