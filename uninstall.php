<?php
/**
 * Runs when the plugin is deleted. Removes data only if the site owner opted in
 * under Settings > Privacy and data.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$mam_opts = get_option( 'mam_settings', array() );
if ( empty( $mam_opts['delete_on_uninstall'] ) ) {
	return;
}

global $wpdb;
foreach ( array( 'forms', 'contacts', 'entries', 'activity', 'email_log', 'webhook_log' ) as $mam_t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mam_{$mam_t}" ); // phpcs:ignore WordPress.DB
}
delete_option( 'mam_settings' );
delete_option( 'mam_db_version' );
delete_option( 'mam_webhooks' );
delete_option( 'mam_error_log' );
delete_transient( 'mam_release' );

$mam_admin = get_role( 'administrator' );
if ( $mam_admin ) {
	foreach ( array( 'mam_manage_forms', 'mam_manage_entries', 'mam_manage_settings' ) as $mam_cap ) {
		$mam_admin->remove_cap( $mam_cap );
	}
}
remove_role( 'mam_client' );
wp_clear_scheduled_hook( 'mam_daily' );

// Uploaded files.
$mam_u   = wp_upload_dir();
$mam_dir = $mam_u['basedir'] . '/membrayn-forms';
if ( is_dir( $mam_dir ) ) {
	$mam_it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $mam_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $mam_it as $mam_f ) {
		$mam_f->isDir() ? @rmdir( $mam_f->getPathname() ) : @unlink( $mam_f->getPathname() ); // phpcs:ignore
	}
	@rmdir( $mam_dir ); // phpcs:ignore
}
