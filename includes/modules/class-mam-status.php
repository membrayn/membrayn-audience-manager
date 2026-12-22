<?php
defined( 'ABSPATH' ) || exit;

/**
 * Optional module: system status page for supporting client sites remotely.
 * Shows environment checks, the plugin error log and a copyable diagnostics block.
 * Diagnostics never include secrets or submitted data.
 */
class MAM_Status {

	public static function init() {
		add_action( 'mam_admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_mam_clear_log', array( __CLASS__, 'handle_clear' ) );
	}

	public static function menu() {
		if ( MAM_Util::can( 'mam_manage_settings' ) ) {
			add_submenu_page( 'mam', 'Status', 'Status', 'read', 'mam-status', array( __CLASS__, 'page' ) );
		}
	}

	/** @return array[] Each: label, state (ok|warn|bad), detail. */
	public static function checks() {
		global $wpdb;
		$c   = array();
		$add = function ( $label, $state, $detail ) use ( &$c ) {
			$c[] = array( 'label' => $label, 'state' => $state, 'detail' => $detail );
		};

		$add( 'Plugin version', 'ok', MAM_VERSION );
		$add( 'PHP version', version_compare( PHP_VERSION, '8.1', '>=' ) ? 'ok' : ( version_compare( PHP_VERSION, '7.4', '>=' ) ? 'warn' : 'bad' ), PHP_VERSION . ( version_compare( PHP_VERSION, '8.1', '<' ) ? ' (8.1 or newer recommended)' : '' ) );
		$add( 'WordPress version', version_compare( get_bloginfo( 'version' ), '6.0', '>=' ) ? 'ok' : 'bad', get_bloginfo( 'version' ) );

		$mem = wp_convert_hr_to_bytes( WP_MEMORY_LIMIT );
		$add( 'Memory limit', $mem >= 128 * MB_IN_BYTES ? 'ok' : 'warn', WP_MEMORY_LIMIT . ( $mem < 128 * MB_IN_BYTES ? ' (128M or more recommended)' : '' ) );
		$add( 'HTTPS', is_ssl() ? 'ok' : 'warn', is_ssl() ? 'Site is served over HTTPS' : 'Not HTTPS. Forms collect personal data, so enable SSL.' );
		$add( 'Encryption (libsodium)', function_exists( 'sodium_crypto_secretbox' ) ? 'ok' : 'bad', function_exists( 'sodium_crypto_secretbox' ) ? 'Available' : 'Missing: stored secrets cannot be encrypted' );

		$dbv = get_option( 'mam_db_version' );
		$add( 'Database version', $dbv === MAM_DB_VERSION ? 'ok' : 'warn', (string) $dbv . ' (expected ' . MAM_DB_VERSION . ')' );
		$missing = array();
		foreach ( MAM_Install::tables() as $t ) {
			$name = $wpdb->prefix . 'mam_' . $t;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) !== $name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$missing[] = $name;
			}
		}
		$add( 'Database tables', $missing ? 'bad' : 'ok', $missing ? 'Missing: ' . implode( ', ', $missing ) : 'All present' );

		$next = wp_next_scheduled( 'mam_daily' );
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$add( 'WP-Cron', 'warn', 'Disabled by DISABLE_WP_CRON. A server cron must call wp-cron.php, or webhook retries and retention cleanup will not run.' );
		} elseif ( ! $next ) {
			$add( 'WP-Cron', 'warn', 'Daily job is not scheduled. Deactivate and reactivate the plugin.' );
		} elseif ( $next < time() - DAY_IN_SECONDS ) {
			$add( 'WP-Cron', 'warn', 'Daily job is overdue (cron may not be running).' );
		} else {
			$add( 'WP-Cron', 'ok', 'Next daily job: ' . get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ), 'Y-m-d H:i' ) );
		}

		$smtp = MAM_Settings::get( 'smtp_enabled' ) && '' !== MAM_Settings::get( 'smtp_host' );
		$add( 'Email sending', $smtp ? 'ok' : 'warn', $smtp ? 'SMTP configured (' . MAM_Settings::get( 'smtp_host' ) . ')' : 'Using default WordPress mail. SMTP is recommended on shared hosting.' );

		$week   = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$failed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mam_email_log WHERE status = 'failed' AND created_at >= %s", $week ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$add( 'Failed emails (7 days)', $failed ? 'bad' : 'ok', (string) $failed );
		$wh     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mam_webhook_log WHERE status <> 'success' AND updated_at >= %s", $week ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$add( 'Undelivered webhooks (7 days)', $wh ? 'warn' : 'ok', (string) $wh );

		$ready = array_keys( array_filter( MAM_Captcha::status() ) );
		$add( 'CAPTCHA', $ready ? 'ok' : 'warn', $ready ? 'Keys saved for: ' . implode( ', ', $ready ) : 'None configured (honeypot and rate limit still protect forms)' );

		$up_ok = MAM_Uploads::ensure_base() && wp_is_writable( MAM_Uploads::base_dir() );
		$add( 'Upload folder', $up_ok ? 'ok' : 'bad', $up_ok ? 'Writable: uploads/' . MAM_Uploads::DIR : 'Not writable. File upload fields will fail.' );
		$sw     = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		$apache = false !== strpos( $sw, 'apache' ) || false !== strpos( $sw, 'litespeed' );
		$add( 'Upload folder protection', $apache ? 'ok' : 'warn', $apache ? 'Direct access blocked by .htaccess. Files are also download-only for staff.' : 'This server may ignore .htaccess (for example Nginx). Block /wp-content/uploads/' . MAM_Uploads::DIR . '/ in the server config. Files already have unguessable names and are download-only for staff.' );
		$add( 'Updates channel', MAM_Updater::repo() ? 'ok' : 'warn', MAM_Updater::repo() ? MAM_Updater::repo() : 'No update repository set' );
		return $c;
	}

	/** Plain-text report to paste into a support message. */
	public static function diagnostics() {
		$lines = array( 'Membrayn Audience Manager diagnostics', 'Site: ' . home_url(), 'Generated: ' . gmdate( 'Y-m-d H:i' ) . ' UTC', '' );
		foreach ( self::checks() as $c ) {
			$lines[] = strtoupper( $c['state'] ) . '  ' . $c['label'] . ': ' . $c['detail'];
		}
		$lines[] = '';
		$lines[] = 'Active plugins: ' . count( (array) get_option( 'active_plugins', array() ) );
		$lines[] = 'Theme: ' . wp_get_theme()->get( 'Name' ) . ' ' . wp_get_theme()->get( 'Version' );
		$lines[] = '';
		$lines[] = 'Recent log:';
		foreach ( array_slice( MAM_Log::all(), 0, 10 ) as $e ) {
			$lines[] = '[' . $e['t'] . ' UTC] ' . $e['l'] . ': ' . $e['m'];
		}
		return implode( "\n", $lines );
	}

	public static function page() {
		if ( ! MAM_Util::can( 'mam_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'membrayn-audience-manager' ), 403 );
		}
		MAM_Admin::head( __( 'Status', 'membrayn-audience-manager' ) );
		echo '<div class="mam-card"><table class="widefat striped mam-status-table"><tbody>';
		$icons = array( 'ok' => '●', 'warn' => '▲', 'bad' => '✖' );
		foreach ( self::checks() as $c ) {
			echo '<tr><td class="mam-st mam-st-' . esc_attr( $c['state'] ) . '" aria-label="' . esc_attr( $c['state'] ) . '">' . esc_html( $icons[ $c['state'] ] ) . '</td><th>' . esc_html( $c['label'] ) . '</th><td>' . esc_html( $c['detail'] ) . '</td></tr>';
		}
		echo '</tbody></table></div>';

		echo '<div class="mam-card"><h2>' . esc_html__( 'Error log', 'membrayn-audience-manager' ) . '</h2>';
		$log = MAM_Log::all();
		if ( ! $log ) {
			echo '<p class="description">' . esc_html__( 'Nothing logged.', 'membrayn-audience-manager' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><tbody>';
			foreach ( $log as $e ) {
				echo '<tr><td style="white-space:nowrap">' . MAM_Util::fmt( $e['t'] ) . '</td><td><span class="mam-badge mam-badge-' . esc_attr( 'error' === $e['l'] ? 'failed' : 'draft' ) . '">' . esc_html( $e['l'] ) . '</span></td><td>' . esc_html( $e['m'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tbody></table><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:10px">';
			wp_nonce_field( 'mam_clear_log' );
			echo '<input type="hidden" name="action" value="mam_clear_log"><button class="button">' . esc_html__( 'Clear log', 'membrayn-audience-manager' ) . '</button></form>';
		}
		echo '</div>';

		echo '<div class="mam-card"><h2>' . esc_html__( 'Diagnostics for support', 'membrayn-audience-manager' ) . '</h2><p class="description">' . esc_html__( 'Copy this into a support message. It contains no passwords, keys or submitted data.', 'membrayn-audience-manager' ) . '</p><textarea readonly rows="14" class="large-text code" onclick="this.select()">' . esc_textarea( self::diagnostics() ) . '</textarea></div>';
		MAM_Admin::foot();
	}

	public static function handle_clear() {
		MAM_Admin::guard( 'mam_manage_settings', 'mam_clear_log' );
		MAM_Log::clear();
		MAM_Admin::back( 'mam-status', array( 'mam_msg' => 'updated' ) );
	}
}
