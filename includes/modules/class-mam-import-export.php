<?php
defined( 'ABSPATH' ) || exit;

/**
 * Optional module: export a form as JSON and import it on another site.
 * Imported forms are always sanitised and saved as drafts.
 */
class MAM_Import_Export {

	public static function init() {
		add_action( 'admin_post_mam_form_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_mam_form_import', array( __CLASS__, 'handle_import' ) );
	}

	public static function export_url( $id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=mam_form_export&id=' . (int) $id ), 'mam_form_export_' . (int) $id );
	}

	public static function import_box() {
		echo '<div class="mam-card mam-import"><h2>' . esc_html__( 'Import a form', 'membrayn-audience-manager' ) . '</h2>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'mam_form_import' );
		echo '<input type="hidden" name="action" value="mam_form_import"><input type="file" name="file" accept=".json,application/json" required> ';
		echo '<button class="button">' . esc_html__( 'Import', 'membrayn-audience-manager' ) . '</button></form></div>';
	}

	public static function handle_export() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		MAM_Admin::guard( 'mam_manage_forms', 'mam_form_export_' . $id );
		$form = MAM_Forms::get( $id );
		if ( ! $form ) {
			MAM_Admin::back( 'mam-forms' );
		}
		$payload = array(
			'membrayn_form' => 1,
			'version'       => MAM_VERSION,
			'title'         => $form->title,
			'fields'        => $form->fields,
			'settings'      => $form->settings,
		);
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( 'membrayn-form-' . $form->title ) . '.json"' );
		echo wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function handle_import() {
		MAM_Admin::guard( 'mam_manage_forms', 'mam_form_import' );
		$tmp = isset( $_FILES['file']['tmp_name'] ) ? $_FILES['file']['tmp_name'] : ''; // phpcs:ignore WordPress.Security
		$ok  = $tmp && is_uploaded_file( $tmp ) && isset( $_FILES['file']['size'] ) && (int) $_FILES['file']['size'] < 1024 * 1024;
		$raw = $ok ? file_get_contents( $tmp ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$d   = json_decode( (string) $raw, true );
		if ( ! is_array( $d ) || empty( $d['membrayn_form'] ) || ! isset( $d['fields'] ) || ! is_array( $d['fields'] ) ) {
			MAM_Admin::back( 'mam-forms', array( 'mam_msg' => 'bad_import' ) );
		}
		$id = MAM_Forms::save(
			0,
			isset( $d['title'] ) && is_string( $d['title'] ) ? $d['title'] : __( 'Imported form', 'membrayn-audience-manager' ),
			'draft',
			$d['fields'],
			isset( $d['settings'] ) ? $d['settings'] : array()
		);
		MAM_Admin::back( 'mam-forms', array( 'action' => 'edit', 'form' => $id, 'mam_msg' => 'imported' ) );
	}
}
