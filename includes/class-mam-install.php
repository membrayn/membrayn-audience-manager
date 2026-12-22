<?php
defined( 'ABSPATH' ) || exit;

/**
 * Activation, schema and versioned migrations.
 *
 * Migrations must be idempotent: dbDelta only changes what differs, and any
 * data migration added later must be safe to run twice.
 */
class MAM_Install {

	public static function activate() {
		self::create_tables();
		self::add_caps();
		if ( ! wp_next_scheduled( 'mam_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'mam_daily' );
		}
		update_option( 'mam_db_version', MAM_DB_VERSION );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'mam_daily' );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'mam_db_version' ) !== MAM_DB_VERSION ) {
			self::create_tables();
			self::add_caps();
			update_option( 'mam_db_version', MAM_DB_VERSION );
		}
		if ( ! wp_next_scheduled( 'mam_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'mam_daily' );
		}
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$c = $wpdb->get_charset_collate();
		$p = $wpdb->prefix . 'mam_';

		$sql   = array();
		$sql[] = "CREATE TABLE {$p}forms (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  title VARCHAR(255) NOT NULL DEFAULT '',
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  fields LONGTEXT NULL,
  settings LONGTEXT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id)
) $c;";

		$sql[] = "CREATE TABLE {$p}contacts (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  email VARCHAR(190) NOT NULL,
  name VARCHAR(255) NOT NULL DEFAULT '',
  phone VARCHAR(50) NOT NULL DEFAULT '',
  tags VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY email (email)
) $c;";

		$sql[] = "CREATE TABLE {$p}entries (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  form_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  contact_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  status VARCHAR(20) NOT NULL DEFAULT 'new',
  assigned_to BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  data LONGTEXT NULL,
  meta LONGTEXT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY form_id (form_id),
  KEY contact_id (contact_id),
  KEY status (status),
  KEY created_at (created_at)
) $c;";

		$sql[] = "CREATE TABLE {$p}activity (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  contact_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  entry_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  type VARCHAR(30) NOT NULL DEFAULT '',
  message TEXT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY contact_id (contact_id),
  KEY entry_id (entry_id)
) $c;";

		$sql[] = "CREATE TABLE {$p}email_log (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  entry_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  recipient VARCHAR(255) NOT NULL DEFAULT '',
  subject VARCHAR(255) NOT NULL DEFAULT '',
  status VARCHAR(20) NOT NULL DEFAULT '',
  error TEXT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY entry_id (entry_id)
) $c;";

		$sql[] = "CREATE TABLE {$p}webhook_log (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  webhook_id VARCHAR(40) NOT NULL DEFAULT '',
  entry_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
  url VARCHAR(500) NOT NULL DEFAULT '',
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  attempts INT(11) NOT NULL DEFAULT 0,
  http_code INT(11) NOT NULL DEFAULT 0,
  response TEXT NULL,
  payload LONGTEXT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY entry_id (entry_id),
  KEY status (status)
) $c;";

		foreach ( $sql as $q ) {
			dbDelta( $q );
		}
	}

	public static function caps() {
		return array( 'mam_manage_forms', 'mam_manage_entries', 'mam_manage_settings' );
	}

	public static function add_caps() {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( self::caps() as $cap ) {
				$admin->add_cap( $cap );
			}
		}
		// A restricted role for client staff: inbox only, no builder or settings.
		if ( ! get_role( 'mam_client' ) ) {
			add_role(
				'mam_client',
				__( 'Audience Manager Client', 'membrayn-audience-manager' ),
				array(
					'read'               => true,
					'mam_manage_entries' => true,
				)
			);
		}
	}

	public static function remove_caps() {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( self::caps() as $cap ) {
				$admin->remove_cap( $cap );
			}
		}
		remove_role( 'mam_client' );
	}

	/** Names of all plugin tables, without prefix. */
	public static function tables() {
		return array( 'forms', 'contacts', 'entries', 'activity', 'email_log', 'webhook_log' );
	}
}
