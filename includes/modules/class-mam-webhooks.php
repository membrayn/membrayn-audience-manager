<?php
defined( 'ABSPATH' ) || exit;

/**
 * Optional module: send each new entry to external URLs (Zapier, Make, n8n, your own API).
 *
 * Deliveries are queued and sent through WP-Cron, so a slow endpoint never delays the
 * visitor's submission. Failures retry twice (after 5 and 15 minutes) and can be retried
 * by hand. Requests are signed with HMAC-SHA256 in the X-Membrayn-Signature header.
 * Uses wp_safe_remote_post, which refuses private and local network addresses.
 */
class MAM_Webhooks {

	const OPTION = 'mam_webhooks';

	public static function init() {
		add_action( 'mam_event_entry_created', array( __CLASS__, 'on_entry' ), 20, 1 );
		add_action( 'mam_webhook_deliver', array( __CLASS__, 'deliver' ), 10, 1 );
		if ( is_admin() ) {
			add_action( 'mam_admin_menu', array( __CLASS__, 'menu' ) );
			add_action( 'admin_post_mam_webhook_save', array( __CLASS__, 'handle_save' ) );
			add_action( 'admin_post_mam_webhook_op', array( __CLASS__, 'handle_op' ) );
			add_action( 'admin_post_mam_webhook_retry', array( __CLASS__, 'handle_retry' ) );
		}
	}

	public static function all() {
		$w = get_option( self::OPTION, array() );
		return is_array( $w ) ? $w : array();
	}

	/** JSON body sent to the endpoint. */
	public static function payload( $p ) {
		$form    = $p['form'];
		$contact = ! empty( $p['contact_id'] ) ? MAM_Contacts::get( $p['contact_id'] ) : null;
		return array(
			'event'   => 'entry.created',
			'site'    => home_url(),
			'form'    => array( 'id' => (int) $form->id, 'title' => $form->title ),
			'entry'   => array(
				'id'         => (int) $p['entry_id'],
				'created_at' => gmdate( 'c' ),
				'admin_url'  => admin_url( 'admin.php?page=mam-entries&entry=' . (int) $p['entry_id'] ),
			),
			'contact' => $contact ? array(
				'id'    => (int) $contact->id,
				'email' => $contact->email,
				'name'  => $contact->name,
				'phone' => $contact->phone,
			) : null,
			'fields'  => $p['keys'],
		);
	}

	/** HMAC signature header value. */
	public static function signature( $body, $secret ) {
		return 'sha256=' . hash_hmac( 'sha256', $body, $secret );
	}

	public static function on_entry( $p ) {
		global $wpdb;
		$queued = false;
		$body   = null;
		foreach ( self::all() as $w ) {
			if ( empty( $w['enabled'] ) || empty( $w['url'] ) ) {
				continue;
			}
			if ( ! empty( $w['form_id'] ) && (int) $w['form_id'] !== (int) $p['form']->id ) {
				continue;
			}
			if ( null === $body ) {
				$body = MAM_Util::json( self::payload( $p ) );
			}
			$wpdb->insert(
				$wpdb->prefix . 'mam_webhook_log',
				array(
					'webhook_id' => $w['id'],
					'entry_id'   => (int) $p['entry_id'],
					'url'        => mb_substr( $w['url'], 0, 500 ),
					'status'     => 'pending',
					'attempts'   => 0,
					'payload'    => $body,
					'created_at' => MAM_Util::now(),
					'updated_at' => MAM_Util::now(),
				)
			);
			wp_schedule_single_event( time(), 'mam_webhook_deliver', array( (int) $wpdb->insert_id ) );
			$queued = true;
		}
		if ( $queued ) {
			spawn_cron();
		}
	}

	public static function deliver( $log_id ) {
		global $wpdb;
		$t   = $wpdb->prefix . 'mam_webhook_log';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $log_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row || 'success' === $row->status ) {
			return;
		}
		$hook = null;
		foreach ( self::all() as $w ) {
			if ( $w['id'] === $row->webhook_id ) {
				$hook = $w;
				break;
			}
		}
		if ( ! $hook ) {
			$wpdb->update( $t, array( 'status' => 'failed', 'response' => 'Webhook was removed', 'updated_at' => MAM_Util::now() ), array( 'id' => $row->id ) );
			return;
		}

		$headers = array(
			'Content-Type'         => 'application/json',
			'X-Membrayn-Event'     => 'entry.created',
			'X-Membrayn-Delivery'  => (string) $row->id,
		);
		$secret  = MAM_Crypto::decrypt( isset( $hook['secret'] ) ? $hook['secret'] : '' );
		if ( '' !== $secret ) {
			$headers['X-Membrayn-Signature'] = self::signature( $row->payload, $secret );
		}
		$res      = wp_safe_remote_post( $hook['url'], array( 'timeout' => 10, 'redirection' => 0, 'headers' => $headers, 'body' => $row->payload ) );
		$attempts = (int) $row->attempts + 1;
		if ( is_wp_error( $res ) ) {
			$code = 0;
			$msg  = $res->get_error_message();
			$ok   = false;
		} else {
			$code = (int) wp_remote_retrieve_response_code( $res );
			$msg  = mb_substr( wp_strip_all_tags( wp_remote_retrieve_body( $res ) ), 0, 300 );
			$ok   = $code >= 200 && $code < 300;
		}
		$wpdb->update(
			$t,
			array( 'status' => $ok ? 'success' : 'failed', 'attempts' => $attempts, 'http_code' => $code, 'response' => $msg, 'updated_at' => MAM_Util::now() ),
			array( 'id' => $row->id )
		);
		if ( ! $ok ) {
			MAM_Log::add( 'error', sprintf( 'Webhook "%s" failed (attempt %d, HTTP %d): %s', isset( $hook['name'] ) ? $hook['name'] : $hook['id'], $attempts, $code, $msg ) );
			if ( $attempts < 3 ) {
				wp_schedule_single_event( time() + ( 1 === $attempts ? 5 * MINUTE_IN_SECONDS : 15 * MINUTE_IN_SECONDS ), 'mam_webhook_deliver', array( (int) $row->id ) );
			}
		}
	}

	/* ------------------------------ Admin ------------------------------ */

	public static function menu() {
		if ( MAM_Util::can( 'mam_manage_settings' ) ) {
			add_submenu_page( 'mam', 'Webhooks', 'Webhooks', 'read', 'mam-webhooks', array( __CLASS__, 'page' ) );
		}
	}

	private static function op_url( $op, $id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=mam_webhook_op&op=' . $op . '&id=' . rawurlencode( $id ) ), 'mam_webhook_op_' . $op . '_' . $id );
	}

	public static function page() {
		global $wpdb;
		if ( ! MAM_Util::can( 'mam_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'membrayn-audience-manager' ), 403 );
		}
		$hooks = self::all();
		$forms = MAM_Forms::all();
		$names = array();
		foreach ( $hooks as $w ) {
			$names[ $w['id'] ] = $w['name'];
		}
		$logs = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}mam_webhook_log ORDER BY id DESC LIMIT 50" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		MAM_Admin::head( __( 'Webhooks', 'membrayn-audience-manager' ) );
		echo '<p class="description">' . esc_html__( 'Send each new entry as JSON to another service (Zapier, Make, n8n or your own endpoint). Deliveries run in the background and retry on failure.', 'membrayn-audience-manager' ) . '</p>';

		echo '<div class="mam-card"><h2>' . esc_html__( 'Endpoints', 'membrayn-audience-manager' ) . '</h2>';
		if ( $hooks ) {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'membrayn-audience-manager' ) . '</th><th>URL</th><th>' . esc_html__( 'Form', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Status', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Signing secret', 'membrayn-audience-manager' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $hooks as $w ) {
				$form_name = __( 'All forms', 'membrayn-audience-manager' );
				foreach ( $forms as $f ) {
					if ( (int) $f->id === (int) $w['form_id'] ) {
						$form_name = $f->title;
					}
				}
				$secret = MAM_Crypto::decrypt( isset( $w['secret'] ) ? $w['secret'] : '' );
				echo '<tr><td>' . esc_html( $w['name'] ) . '</td><td><code>' . esc_html( $w['url'] ) . '</code></td><td>' . esc_html( $form_name ) . '</td>';
				echo '<td><span class="mam-badge mam-badge-' . ( $w['enabled'] ? 'active' : 'draft' ) . '">' . esc_html( $w['enabled'] ? __( 'Enabled', 'membrayn-audience-manager' ) : __( 'Paused', 'membrayn-audience-manager' ) ) . '</span></td>';
				echo '<td>' . ( $secret ? '<details><summary>' . esc_html__( 'Show', 'membrayn-audience-manager' ) . '</summary><code>' . esc_html( $secret ) . '</code></details>' : '—' ) . '</td>';
				echo '<td><a href="' . esc_url( self::op_url( 'toggle', $w['id'] ) ) . '">' . esc_html( $w['enabled'] ? __( 'Pause', 'membrayn-audience-manager' ) : __( 'Resume', 'membrayn-audience-manager' ) ) . '</a> | <a class="mam-danger" href="' . esc_url( self::op_url( 'delete', $w['id'] ) ) . '" onclick="return confirm(\'' . esc_js( __( 'Delete this webhook?', 'membrayn-audience-manager' ) ) . '\')">' . esc_html__( 'Delete', 'membrayn-audience-manager' ) . '</a></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tbody></table>';
		} else {
			echo '<p class="description">' . esc_html__( 'No webhooks yet.', 'membrayn-audience-manager' ) . '</p>';
		}
		echo '<h3>' . esc_html__( 'Add a webhook', 'membrayn-audience-manager' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'mam_webhook_save' );
		echo '<input type="hidden" name="action" value="mam_webhook_save"><table class="form-table" role="presentation">';
		echo '<tr><th><label for="wh_name">' . esc_html__( 'Name', 'membrayn-audience-manager' ) . '</label></th><td><input type="text" id="wh_name" name="name" class="regular-text" required></td></tr>';
		echo '<tr><th><label for="wh_url">URL</label></th><td><input type="url" id="wh_url" name="url" class="large-text" placeholder="https://hooks.example.com/..." required></td></tr>';
		echo '<tr><th><label for="wh_form">' . esc_html__( 'Send entries from', 'membrayn-audience-manager' ) . '</label></th><td><select id="wh_form" name="form_id"><option value="0">' . esc_html__( 'All forms', 'membrayn-audience-manager' ) . '</option>';
		foreach ( $forms as $f ) {
			echo '<option value="' . (int) $f->id . '">' . esc_html( $f->title ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th><label for="wh_secret">' . esc_html__( 'Signing secret', 'membrayn-audience-manager' ) . '</label></th><td><input type="text" id="wh_secret" name="secret" class="regular-text" autocomplete="off"><p class="description">' . esc_html__( 'Leave blank to generate one. Requests carry an X-Membrayn-Signature header (HMAC-SHA256 of the body) so the receiver can verify them.', 'membrayn-audience-manager' ) . '</p></td></tr>';
		echo '</table>';
		submit_button( __( 'Add webhook', 'membrayn-audience-manager' ), 'primary', 'submit', false );
		echo '</form></div>';

		echo '<div class="mam-card"><h2>' . esc_html__( 'Delivery log', 'membrayn-audience-manager' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Date', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Webhook', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Entry', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Status', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Tries', 'membrayn-audience-manager' ) . '</th><th>HTTP</th><th>' . esc_html__( 'Response', 'membrayn-audience-manager' ) . '</th><th></th></tr></thead><tbody>';
		if ( ! $logs ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No deliveries yet.', 'membrayn-audience-manager' ) . '</td></tr>';
		}
		foreach ( $logs as $l ) {
			echo '<tr><td>' . MAM_Util::fmt( $l->updated_at ) . '</td><td>' . esc_html( isset( $names[ $l->webhook_id ] ) ? $names[ $l->webhook_id ] : '—' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td><a href="' . esc_url( MAM_Admin::url( 'mam-entries', array( 'entry' => $l->entry_id ) ) ) . '">#' . (int) $l->entry_id . '</a></td>';
			echo '<td><span class="mam-badge mam-badge-' . esc_attr( 'success' === $l->status ? 'sent' : $l->status ) . '">' . esc_html( ucfirst( $l->status ) ) . '</span></td><td>' . (int) $l->attempts . '</td><td>' . ( $l->http_code ? (int) $l->http_code : '—' ) . '</td><td>' . esc_html( mb_substr( (string) $l->response, 0, 120 ) ) . '</td><td>';
			if ( 'success' !== $l->status ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'mam_webhook_retry' );
				echo '<input type="hidden" name="action" value="mam_webhook_retry"><input type="hidden" name="log_id" value="' . (int) $l->id . '"><button class="button button-small">' . esc_html__( 'Retry', 'membrayn-audience-manager' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		MAM_Admin::foot();
	}

	public static function handle_save() {
		MAM_Admin::guard( 'mam_manage_settings', 'mam_webhook_save' );
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$url  = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
		if ( '' === $name || ! wp_http_validate_url( $url ) || 0 !== strpos( $url, 'http' ) ) {
			MAM_Admin::back( 'mam-webhooks', array( 'mam_msg' => 'bad_input' ) );
		}
		$secret = isset( $_POST['secret'] ) ? sanitize_text_field( wp_unslash( $_POST['secret'] ) ) : '';
		if ( '' === $secret ) {
			$secret = wp_generate_password( 32, false, false );
		}
		$hooks   = self::all();
		$hooks[] = array(
			'id'      => 'w_' . strtolower( wp_generate_password( 8, false, false ) ),
			'name'    => $name,
			'url'     => $url,
			'form_id' => isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0,
			'secret'  => MAM_Crypto::encrypt( $secret ),
			'enabled' => 1,
		);
		update_option( self::OPTION, $hooks, false );
		MAM_Admin::back( 'mam-webhooks', array( 'mam_msg' => 'saved' ) );
	}

	public static function handle_op() {
		$op = isset( $_GET['op'] ) ? sanitize_key( wp_unslash( $_GET['op'] ) ) : '';
		$id = isset( $_GET['id'] ) ? preg_replace( '/[^a-z0-9_]/', '', strtolower( wp_unslash( $_GET['id'] ) ) ) : '';
		MAM_Admin::guard( 'mam_manage_settings', 'mam_webhook_op_' . $op . '_' . $id );
		$hooks = self::all();
		foreach ( $hooks as $i => $w ) {
			if ( $w['id'] !== $id ) {
				continue;
			}
			if ( 'toggle' === $op ) {
				$hooks[ $i ]['enabled'] = empty( $w['enabled'] ) ? 1 : 0;
			} elseif ( 'delete' === $op ) {
				unset( $hooks[ $i ] );
			}
		}
		update_option( self::OPTION, array_values( $hooks ), false );
		MAM_Admin::back( 'mam-webhooks', array( 'mam_msg' => 'updated' ) );
	}

	public static function handle_retry() {
		MAM_Admin::guard( 'mam_manage_settings', 'mam_webhook_retry' );
		global $wpdb;
		$id = isset( $_POST['log_id'] ) ? absint( $_POST['log_id'] ) : 0;
		$wpdb->update( $wpdb->prefix . 'mam_webhook_log', array( 'status' => 'pending', 'attempts' => 0, 'updated_at' => MAM_Util::now() ), array( 'id' => $id ) );
		wp_schedule_single_event( time(), 'mam_webhook_deliver', array( $id ) );
		spawn_cron();
		MAM_Admin::back( 'mam-webhooks', array( 'mam_msg' => 'updated' ) );
	}
}
