<?php
defined( 'ABSPATH' ) || exit;

/**
 * Centralised plugin settings (single option).
 */
class MAM_Settings {

	const OPTION = 'mam_settings';

	public static function defaults() {
		return array(
			'from_name'           => '',
			'from_email'          => '',
			'smtp_enabled'        => 0,
			'smtp_host'           => '',
			'smtp_port'           => 587,
			'smtp_secure'         => 'tls',
			'smtp_user'           => '',
			'smtp_pass'           => '', // Encrypted.
			'turnstile_site'      => '',
			'turnstile_secret'    => '', // Encrypted.
			'recaptcha_site'      => '',
			'recaptcha_secret'    => '', // Encrypted.
			'hcaptcha_site'       => '',
			'hcaptcha_secret'     => '', // Encrypted.
			'rate_limit'          => 10,
			'privacy_url'         => '',
			'retention_days'      => 0,
			'store_ip'            => 0,
			'delete_on_uninstall' => 0,
			'whatsapp_number'     => '',
			'brand_name'          => '',
			'brand_logo'          => '',
			'update_repo'         => '',
			'update_token'        => '', // Encrypted.
			'modules'             => array(
				'dashboard'     => 1,
				'import_export' => 1,
				'webhooks'      => 1,
				'status'        => 1,
			),
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array_merge( self::defaults(), $saved );
		$mods  = isset( $saved['modules'] ) && is_array( $saved['modules'] ) ? $saved['modules'] : array();
		$out['modules'] = array_merge( self::defaults()['modules'], $mods );
		return $out;
	}

	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	public static function update( array $new ) {
		update_option( self::OPTION, array_merge( self::all(), $new ) );
	}

	/** Decrypted value of a secret setting. */
	public static function secret( $key ) {
		return MAM_Crypto::decrypt( self::get( $key, '' ) );
	}
}
