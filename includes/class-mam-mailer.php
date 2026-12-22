<?php
defined( 'ABSPATH' ) || exit;

/**
 * Email delivery: optional SMTP configuration plus a log of every message
 * the plugin sends, including the error when sending fails.
 */
class MAM_Mailer {

	private static $last_error = '';

	public static function init() {
		add_action( 'phpmailer_init', array( __CLASS__, 'smtp' ) );
		add_action( 'wp_mail_failed', array( __CLASS__, 'failed' ) );
		add_filter( 'wp_mail_from', array( __CLASS__, 'from_email' ) );
		add_filter( 'wp_mail_from_name', array( __CLASS__, 'from_name' ) );
	}

	public static function from_email( $email ) {
		$set = MAM_Settings::get( 'from_email' );
		return is_email( $set ) ? $set : $email;
	}

	public static function from_name( $name ) {
		$set = MAM_Settings::get( 'from_name' );
		return '' !== $set ? $set : $name;
	}

	/** @param PHPMailer\PHPMailer\PHPMailer $mailer */
	public static function smtp( $mailer ) {
		if ( ! MAM_Settings::get( 'smtp_enabled' ) || '' === MAM_Settings::get( 'smtp_host' ) ) {
			return;
		}
		$secure = MAM_Settings::get( 'smtp_secure' );
		$mailer->isSMTP();
		$mailer->Host        = MAM_Settings::get( 'smtp_host' );
		$mailer->Port        = (int) MAM_Settings::get( 'smtp_port' );
		$mailer->SMTPSecure  = in_array( $secure, array( 'tls', 'ssl' ), true ) ? $secure : '';
		$mailer->SMTPAutoTLS = '' !== $mailer->SMTPSecure;
		$user                = MAM_Settings::get( 'smtp_user' );
		if ( '' !== $user ) {
			$mailer->SMTPAuth = true;
			$mailer->Username = $user;
			$mailer->Password = MAM_Settings::secret( 'smtp_pass' );
		}
	}

	public static function failed( $error ) {
		self::$last_error = $error instanceof WP_Error ? $error->get_error_message() : 'Unknown error';
	}

	/**
	 * Send an HTML email and record the result in the email log.
	 *
	 * @param string|array $to
	 * @return bool
	 */
	public static function send( $to, $subject, $html, $headers = array(), $entry_id = 0 ) {
		global $wpdb;
		self::$last_error = '';
		$headers[]        = 'Content-Type: text/html; charset=UTF-8';
		$ok               = wp_mail( $to, $subject, $html, $headers );
		$wpdb->insert(
			$wpdb->prefix . 'mam_email_log',
			array(
				'entry_id'   => (int) $entry_id,
				'recipient'  => mb_substr( is_array( $to ) ? implode( ', ', $to ) : $to, 0, 255 ),
				'subject'    => mb_substr( $subject, 0, 255 ),
				'status'     => $ok ? 'sent' : 'failed',
				'error'      => $ok ? '' : ( self::$last_error ? self::$last_error : 'wp_mail returned false' ),
				'created_at' => MAM_Util::now(),
			)
		);
		if ( ! $ok ) {
			MAM_Log::add( 'error', 'Email failed: ' . ( self::$last_error ? self::$last_error : 'wp_mail returned false' ) );
		}
		return $ok;
	}
}
