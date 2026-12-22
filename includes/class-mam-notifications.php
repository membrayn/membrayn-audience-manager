<?php
defined( 'ABSPATH' ) || exit;

/**
 * Email notifications. Subscribes to the entry.created event, so other
 * subscribers (webhooks, workflows) can be added without touching this class.
 */
class MAM_Notifications {

	public static function init() {
		add_action( 'mam_event_entry_created', array( __CLASS__, 'on_entry' ), 10, 1 );
	}

	public static function on_entry( $p ) {
		$form = $p['form'];
		foreach ( $form->settings['notifications'] as $n ) {
			if ( empty( $n['enabled'] ) ) {
				continue;
			}
			if ( ! empty( $n['logic'] ) && ! MAM_Logic::evaluate( $n['logic'], $p['values'] ) ) {
				continue;
			}
			self::send( $n, $p );
		}
	}

	private static function send( $n, $p ) {
		$form = $p['form'];

		// Plain values for recipients, subject and reply-to.
		$plain = array(
			'form_title'  => $form->title,
			'entry_id'    => (string) $p['entry_id'],
			'site_name'   => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'admin_email' => get_option( 'admin_email' ),
			'entry_url'   => admin_url( 'admin.php?page=mam-entries&entry=' . (int) $p['entry_id'] ),
			'date'        => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
		);
		foreach ( $p['keys'] as $k => $v ) {
			$plain[ $k ] = MAM_Util::flat( $v );
		}

		$to = array();
		foreach ( explode( ',', MAM_Util::merge( $n['to'], $plain ) ) as $addr ) {
			$addr = sanitize_email( trim( $addr ) );
			if ( is_email( $addr ) ) {
				$to[] = $addr;
			}
		}
		$to = array_values( array_unique( $to ) );
		if ( ! $to ) {
			return;
		}

		$subject = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( MAM_Util::merge( $n['subject'], $plain ) ) ) );

		$headers  = array();
		$reply_to = sanitize_email( trim( MAM_Util::merge( $n['reply_to'], $plain ) ) );
		if ( is_email( $reply_to ) ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		// HTML body: template text and values are escaped, {all_fields} is a built table.
		$escaped = array();
		foreach ( $plain as $k => $v ) {
			$escaped[ $k ] = esc_html( $v );
		}
		$escaped['all_fields'] = self::table( $p['rows'] );
		$escaped['entry_url']  = '<a href="' . esc_url( $plain['entry_url'] ) . '">' . esc_html( $plain['entry_url'] ) . '</a>';
		$body = nl2br( MAM_Util::merge( esc_html( $n['message'] ), $escaped ) );
		$html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#1f2937">' . $body . '</div>';

		MAM_Mailer::send( $to, $subject, $html, $headers, $p['entry_id'] );
	}

	private static function table( $rows ) {
		$h = '<table cellpadding="8" cellspacing="0" style="border-collapse:collapse;width:100%;max-width:640px">';
		foreach ( $rows as $r ) {
			$v = MAM_Util::flat( $r['value'] );
			if ( '' === $v ) {
				continue;
			}
			$h .= '<tr><td style="border:1px solid #e5e7eb;background:#f9fafb;font-weight:600;width:35%;vertical-align:top">' . esc_html( $r['label'] ) . '</td>'
				. '<td style="border:1px solid #e5e7eb;vertical-align:top">' . nl2br( esc_html( $v ) ) . '</td></tr>';
		}
		return $h . '</table>';
	}
}
