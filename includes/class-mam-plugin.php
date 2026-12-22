<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plugin loader and module registry.
 *
 * Core classes are always loaded. Optional modules live in includes/modules/
 * and are only loaded when enabled, so a disabled module costs nothing.
 */
class MAM_Plugin {

	public static function modules() {
		return array(
			'dashboard'     => array(
				'label' => __( 'Dashboard', 'membrayn-audience-manager' ),
				'desc'  => __( 'Totals, recent submissions and a 14-day trend.', 'membrayn-audience-manager' ),
				'file'  => 'modules/class-mam-dashboard.php',
				'class' => 'MAM_Dashboard',
				'admin_only' => true,
			),
			'import_export' => array(
				'label' => __( 'Form import and export', 'membrayn-audience-manager' ),
				'desc'  => __( 'Move form setups between sites as JSON files.', 'membrayn-audience-manager' ),
				'file'  => 'modules/class-mam-import-export.php',
				'class' => 'MAM_Import_Export',
				'admin_only' => true,
			),
			'webhooks'      => array(
				'label' => __( 'Webhooks', 'membrayn-audience-manager' ),
				'desc'  => __( 'Send entries to Zapier, Make, n8n or your own endpoint, with a delivery log and retries.', 'membrayn-audience-manager' ),
				'file'  => 'modules/class-mam-webhooks.php',
				'class' => 'MAM_Webhooks',
				'admin_only' => false,
			),
			'status'        => array(
				'label' => __( 'Status page', 'membrayn-audience-manager' ),
				'desc'  => __( 'Environment checks, error log and copyable diagnostics for support.', 'membrayn-audience-manager' ),
				'file'  => 'modules/class-mam-status.php',
				'class' => 'MAM_Status',
				'admin_only' => true,
			),
		);
	}

	public static function module_enabled( $slug ) {
		$mods = MAM_Settings::get( 'modules', array() );
		return ! empty( $mods[ $slug ] );
	}

	public static function boot() {
		MAM_Install::maybe_upgrade();
		load_plugin_textdomain( 'membrayn-audience-manager', false, dirname( plugin_basename( MAM_FILE ) ) . '/languages' );

		MAM_Mailer::init();
		MAM_Renderer::init();
		MAM_Submission::init();
		MAM_Notifications::init();
		MAM_Rest::init();
		MAM_Privacy::init();
		MAM_Updater::init();
		add_action(
			'elementor/widgets/register',
			function ( $widgets_manager ) {
				require_once MAM_DIR . 'includes/integrations/class-mam-elementor-widget.php';
				$widgets_manager->register( new MAM_Elementor_Widget() );
			}
		);
		add_action( 'mam_daily', array( __CLASS__, 'daily' ) );

		foreach ( self::modules() as $slug => $m ) {
			if ( ! self::module_enabled( $slug ) || ( $m['admin_only'] && ! is_admin() ) ) {
				continue;
			}
			require_once MAM_DIR . 'includes/' . $m['file'];
			call_user_func( array( $m['class'], 'init' ) );
		}

		if ( is_admin() ) {
			MAM_Admin::init();
			MAM_Uploads::init();
			MAM_Entries_Admin::init();
		}
	}

	/** Daily housekeeping: apply the data retention setting. */
	public static function daily() {
		global $wpdb;
		$days = (int) MAM_Settings::get( 'retention_days' );

		// Webhook delivery logs contain submitted data, so they are always purged (30 days at most).
		$wh_days = $days > 0 ? min( 30, $days ) : 30;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}mam_webhook_log WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - $wh_days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		if ( $days < 1 ) {
			return;
		}
		$cut = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$p   = $wpdb->prefix . 'mam_';
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$p}entries WHERE created_at < %s LIMIT 500", $cut ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		MAM_Uploads::delete_for_entries( $ids );
		foreach ( $ids as $id ) {
			$wpdb->delete( $p . 'entries', array( 'id' => (int) $id ) );
			$wpdb->delete( $p . 'activity', array( 'entry_id' => (int) $id ) );
			$wpdb->delete( $p . 'email_log', array( 'entry_id' => (int) $id ) );
			$wpdb->delete( $p . 'webhook_log', array( 'entry_id' => (int) $id ) );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}email_log WHERE created_at < %s", $cut ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}
}
