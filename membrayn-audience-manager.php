<?php
/**
 * Plugin Name:       Membrayn Audience Manager
 * Description:       Free, self-hosted forms, enquiries and customer records for WordPress. Modular and privacy-conscious, with no subscriptions or mandatory external services.
 * Version:           0.3.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Membrayn
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       membrayn-audience-manager
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'MAM_VERSION', '0.3.0' );
define( 'MAM_DB_VERSION', '2' );
define( 'MAM_FILE', __FILE__ );
define( 'MAM_DIR', plugin_dir_path( __FILE__ ) );
define( 'MAM_URL', plugin_dir_url( __FILE__ ) );

$mam_includes = array(
	'util', 'log', 'crypto', 'settings', 'events', 'install', 'forms', 'templates', 'contacts',
	'mailer', 'captcha', 'uploads', 'renderer', 'submission', 'notifications', 'rest', 'privacy',
	'admin', 'entries-admin', 'updater', 'plugin',
);
foreach ( $mam_includes as $mam_file ) {
	require_once MAM_DIR . 'includes/class-mam-' . $mam_file . '.php';
}
unset( $mam_includes, $mam_file );

register_activation_hook( MAM_FILE, array( 'MAM_Install', 'activate' ) );
register_deactivation_hook( MAM_FILE, array( 'MAM_Install', 'deactivate' ) );
add_action( 'plugins_loaded', array( 'MAM_Plugin', 'boot' ) );
