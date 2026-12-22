<?php
defined( 'ABSPATH' ) || exit;

/**
 * File uploads for forms.
 *
 * Safeguards:
 * - Extension allowlist per field, plus a permanent denylist of executable types.
 * - Real type check with wp_check_filetype_and_ext (not just the file name).
 * - Files are stored under wp-content/uploads/membrayn-forms/<random>/<random>.<ext>,
 *   with .htaccess and index.php guards. Names are not guessable.
 * - Files are never linked publicly: staff download them through an authenticated,
 *   nonce-protected handler.
 * - Files are only moved after the whole submission has validated, so rejected
 *   submissions leave nothing behind.
 *
 * On Nginx, .htaccess is ignored. Block /wp-content/uploads/membrayn-forms/ in the
 * server config for defence in depth (the Status page reminds you).
 */
class MAM_Uploads {

	const DIR = 'membrayn-forms';

	public static function init() {
		add_action( 'admin_post_mam_download_file', array( __CLASS__, 'handle_download' ) );
	}

	/** Extensions that can never be accepted, whatever the field says. */
	public static function denied() {
		return array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pl', 'py', 'cgi', 'asp', 'aspx', 'jsp', 'exe', 'bat', 'cmd', 'com', 'sh', 'js', 'mjs', 'html', 'htm', 'xhtml', 'svg', 'swf', 'htaccess', 'ini', 'dll', 'msi' );
	}

	public static function default_extensions() {
		return 'jpg,jpeg,png,pdf,doc,docx';
	}

	/** Clean a comma-separated extension list: lowercase, alphanumeric, denylist removed. */
	public static function clean_extensions( $list ) {
		$out = array();
		foreach ( explode( ',', strtolower( (string) $list ) ) as $e ) {
			$e = preg_replace( '/[^a-z0-9]/', '', $e );
			if ( '' !== $e && ! in_array( $e, self::denied(), true ) && ! in_array( $e, $out, true ) ) {
				$out[] = $e;
			}
		}
		return $out ? implode( ',', $out ) : self::default_extensions();
	}

	public static function base_dir() {
		$u = wp_upload_dir();
		return rtrim( $u['basedir'], '/\\' ) . '/' . self::DIR;
	}

	public static function ensure_base() {
		$dir = self::base_dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "# Membrayn: no direct access.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return true;
	}

	/**
	 * Validate an uploaded file against a field. Nothing is moved here.
	 *
	 * @param array $f    Field definition.
	 * @param array $file PHP upload array (name, tmp_name, size, error).
	 * @return string Error message, or '' when acceptable.
	 */
	public static function check( $f, $file ) {
		$max_mb = max( 1, min( 25, isset( $f['max_mb'] ) ? (int) $f['max_mb'] : 5 ) );
		$max    = min( $max_mb * MB_IN_BYTES, (int) wp_max_upload_size() );
		$err    = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;

		if ( UPLOAD_ERR_INI_SIZE === $err || UPLOAD_ERR_FORM_SIZE === $err ) {
			/* translators: %d: size in megabytes */
			return sprintf( __( 'The file is too large (maximum %d MB).', 'membrayn-audience-manager' ), (int) floor( $max / MB_IN_BYTES ) );
		}
		if ( UPLOAD_ERR_OK !== $err || empty( $file['tmp_name'] ) ) {
			return __( 'The file could not be uploaded. Please try again.', 'membrayn-audience-manager' );
		}
		if ( (int) $file['size'] > $max || (int) $file['size'] <= 0 ) {
			/* translators: %d: size in megabytes */
			return sprintf( __( 'The file is too large (maximum %d MB).', 'membrayn-audience-manager' ), max( 1, (int) floor( $max / MB_IN_BYTES ) ) );
		}

		$name    = isset( $file['name'] ) ? (string) $file['name'] : '';
		$ext     = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$allowed = explode( ',', self::clean_extensions( isset( $f['extensions'] ) ? $f['extensions'] : '' ) );
		$bad_msg = sprintf(
			/* translators: %s: list of file extensions */
			__( 'This file type is not allowed. Allowed: %s.', 'membrayn-audience-manager' ),
			implode( ', ', $allowed )
		);
		if ( '' === $ext || ! in_array( $ext, $allowed, true ) || in_array( $ext, self::denied(), true ) ) {
			return $bad_msg;
		}
		// Reject names that hide an executable extension, such as shell.php.jpg.
		if ( preg_match( '/\.(' . implode( '|', array_map( 'preg_quote', self::denied() ) ) . ')(\.|$)/i', $name ) ) {
			return $bad_msg;
		}
		// The real content must match a type WordPress recognises for this extension.
		$real = wp_check_filetype_and_ext( $file['tmp_name'], $name );
		if ( empty( $real['ext'] ) || empty( $real['type'] ) ) {
			return __( 'The file content does not match its type.', 'membrayn-audience-manager' );
		}
		return '';
	}

	/**
	 * Move a validated upload into protected storage.
	 *
	 * @return array|null name, path (relative), size, type; null on failure.
	 */
	public static function store( $file ) {
		if ( ! is_uploaded_file( $file['tmp_name'] ) || ! self::ensure_base() ) {
			return null;
		}
		$name = sanitize_file_name( (string) $file['name'] );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$real = wp_check_filetype_and_ext( $file['tmp_name'], $name );
		$sub  = bin2hex( random_bytes( 8 ) );
		$dir  = self::base_dir() . '/' . $sub;
		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		$rel  = $sub . '/' . bin2hex( random_bytes( 16 ) ) . '.' . $ext;
		$dest = self::base_dir() . '/' . $rel;
		if ( ! move_uploaded_file( $file['tmp_name'], $dest ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return null;
		}
		chmod( $dest, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return array(
			'name' => $name,
			'path' => $rel,
			'size' => (int) $file['size'],
			'type' => ! empty( $real['type'] ) ? $real['type'] : 'application/octet-stream',
		);
	}

	/** Absolute path for a stored relative path, or '' if it escapes the uploads folder. */
	public static function resolve( $rel ) {
		$base = realpath( self::base_dir() );
		$path = $base ? realpath( $base . '/' . ltrim( (string) $rel, '/\\' ) ) : false;
		if ( ! $base || ! $path || 0 !== strpos( $path, $base . DIRECTORY_SEPARATOR ) || ! is_file( $path ) ) {
			return '';
		}
		return $path;
	}

	/** Delete the stored files referenced by entry rows. */
	public static function delete_rows_files( $rows ) {
		foreach ( (array) $rows as $r ) {
			if ( empty( $r['file']['path'] ) ) {
				continue;
			}
			$abs = self::resolve( $r['file']['path'] );
			if ( '' !== $abs ) {
				@unlink( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				@rmdir( dirname( $abs ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		}
	}

	/** Delete files of the given entries (call before deleting the entry rows). */
	public static function delete_for_entries( $entry_ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', (array) $entry_ids ) );
		if ( ! $ids ) {
			return;
		}
		$in   = implode( ',', $ids );
		$rows = $wpdb->get_col( "SELECT data FROM {$wpdb->prefix}mam_entries WHERE id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $json ) {
			self::delete_rows_files( json_decode( (string) $json, true ) );
		}
	}

	/** Remove the whole uploads folder (used on opt-in uninstall). */
	public static function delete_all() {
		$base = self::base_dir();
		if ( ! is_dir( $base ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore
		}
		@rmdir( $base ); // phpcs:ignore
	}

	public static function download_url( $entry_id, $field_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=mam_download_file&entry_id=' . (int) $entry_id . '&field=' . rawurlencode( $field_id ) ), 'mam_dl_' . (int) $entry_id . '_' . $field_id );
	}

	/** Authenticated download. */
	public static function handle_download() {
		global $wpdb;
		$eid = isset( $_GET['entry_id'] ) ? absint( $_GET['entry_id'] ) : 0;
		$fid = isset( $_GET['field'] ) ? preg_replace( '/[^a-z0-9_]/', '', strtolower( wp_unslash( $_GET['field'] ) ) ) : '';
		MAM_Admin::guard( 'mam_manage_entries', 'mam_dl_' . $eid . '_' . $fid );

		$json = $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}mam_entries WHERE id = %d", $eid ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( (array) json_decode( (string) $json, true ) as $r ) {
			if ( isset( $r['id'], $r['file']['path'] ) && $r['id'] === $fid ) {
				$abs = self::resolve( $r['file']['path'] );
				if ( '' === $abs ) {
					break;
				}
				nocache_headers();
				header( 'Content-Type: ' . ( ! empty( $r['file']['type'] ) ? $r['file']['type'] : 'application/octet-stream' ) );
				header( 'Content-Disposition: attachment; filename="' . str_replace( array( '"', "\r", "\n" ), '', sanitize_file_name( $r['file']['name'] ) ) . '"' );
				header( 'X-Content-Type-Options: nosniff' );
				header( 'Content-Length: ' . filesize( $abs ) );
				readfile( $abs ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				exit;
			}
		}
		wp_die( esc_html__( 'File not found.', 'membrayn-audience-manager' ), 404 );
	}
}
