<?php
defined( 'ABSPATH' ) || exit;

/**
 * Admin screens: menus, forms, settings and email log.
 */
class MAM_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_mam_create_form', array( __CLASS__, 'handle_create' ) );
		add_action( 'admin_post_mam_form_op', array( __CLASS__, 'handle_form_op' ) );
		add_action( 'admin_post_mam_save_settings', array( __CLASS__, 'handle_settings' ) );
		add_action( 'admin_post_mam_test_email', array( __CLASS__, 'handle_test_email' ) );
		add_filter( 'admin_footer_text', array( __CLASS__, 'footer_text' ) );
	}

	public static function footer_text( $text ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$brand = trim( (string) MAM_Settings::get( 'brand_name' ) );
		if ( 0 === strpos( $page, 'mam' ) && '' !== $brand ) {
			/* translators: %s: agency or brand name */
			return esc_html( sprintf( __( 'Managed by %s', 'membrayn-audience-manager' ), $brand ) );
		}
		return $text;
	}

	/* ------------------------------ Helpers ------------------------------ */

	public static function url( $page, $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . $page ) );
	}

	public static function back( $page, $args = array() ) {
		wp_safe_redirect( self::url( $page, $args ) );
		exit;
	}

	/** Verify capability and nonce for an admin-post handler. */
	public static function guard( $cap, $nonce_action ) {
		if ( ! MAM_Util::can( $cap ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'membrayn-audience-manager' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	public static function head( $title, $actions = '' ) {
		echo '<div class="wrap mam-wrap"><h1 class="wp-heading-inline">' . esc_html( $title ) . '</h1> ' . $actions . '<hr class="wp-header-end">'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::notices();
	}

	public static function foot() {
		echo '</div>';
	}

	private static function notices() {
		if ( empty( $_GET['mam_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$code = sanitize_key( wp_unslash( $_GET['mam_msg'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$map  = array(
			'saved'      => array( 'success', __( 'Saved.', 'membrayn-audience-manager' ) ),
			'deleted'    => array( 'success', __( 'Deleted.', 'membrayn-audience-manager' ) ),
			'duplicated' => array( 'success', __( 'Form duplicated. The copy is a draft.', 'membrayn-audience-manager' ) ),
			'imported'   => array( 'success', __( 'Form imported. It is saved as a draft.', 'membrayn-audience-manager' ) ),
			'bad_import' => array( 'error', __( 'That file is not a valid Membrayn form export.', 'membrayn-audience-manager' ) ),
			'test_ok'    => array( 'success', __( 'Test email sent. Check the inbox and the Email log.', 'membrayn-audience-manager' ) ),
			'test_fail'  => array( 'error', __( 'Test email failed. See the Email log for the error.', 'membrayn-audience-manager' ) ),
			'updated'    => array( 'success', __( 'Updated.', 'membrayn-audience-manager' ) ),
			'bad_input'  => array( 'error', __( 'That input is not valid. Check the fields and try again.', 'membrayn-audience-manager' ) ),
		);
		if ( isset( $map[ $code ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $map[ $code ][0] ) . ' is-dismissible"><p>' . esc_html( $map[ $code ][1] ) . '</p></div>';
		}
	}

	/* ------------------------------- Menu ------------------------------- */

	public static function menu() {
		global $wpdb;
		$new   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mam_entries WHERE status = 'new'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$badge = $new > 0 ? ' <span class="awaiting-mod">' . (int) $new . '</span>' : '';
		$dash  = MAM_Plugin::module_enabled( 'dashboard' );
		$forms = MAM_Util::can( 'mam_manage_forms' );

		$brand = trim( (string) MAM_Settings::get( 'brand_name' ) );
		$label = '' !== $brand ? $brand : 'Audience Manager';
		$logo  = esc_url_raw( (string) MAM_Settings::get( 'brand_logo' ) );
		$hook  = add_menu_page(
			$label,
			$label . $badge,
			'read',
			'mam',
			$dash ? array( 'MAM_Dashboard', 'render' ) : '__return_null',
			'' !== $logo ? $logo : 'dashicons-groups',
			26
		);
		if ( ! $dash ) {
			add_action( 'load-' . $hook, function () {
				self::back( MAM_Util::can( 'mam_manage_forms' ) ? 'mam-forms' : 'mam-entries' );
			} );
		}

		if ( $dash ) {
			add_submenu_page( 'mam', 'Dashboard', 'Dashboard', 'read', 'mam', array( 'MAM_Dashboard', 'render' ) );
		}
		if ( $forms ) {
			add_submenu_page( 'mam', 'Forms', 'Forms', 'read', 'mam-forms', array( __CLASS__, 'page_forms' ) );
		}
		add_submenu_page( 'mam', 'Entries', 'Entries' . $badge, 'read', 'mam-entries', array( 'MAM_Entries_Admin', 'page_entries' ) );
		add_submenu_page( 'mam', 'Contacts', 'Contacts', 'read', 'mam-contacts', array( 'MAM_Entries_Admin', 'page_contacts' ) );
		if ( $forms ) {
			add_submenu_page( 'mam', 'Email log', 'Email log', 'read', 'mam-email-log', array( __CLASS__, 'page_email_log' ) );
		}
		// Modules add their own submenus here.
		do_action( 'mam_admin_menu' );
		if ( MAM_Util::can( 'mam_manage_settings' ) ) {
			add_submenu_page( 'mam', 'Settings', 'Settings', 'read', 'mam-settings', array( __CLASS__, 'page_settings' ) );
		}
		if ( ! $dash ) {
			remove_submenu_page( 'mam', 'mam' );
		}
	}

	public static function assets() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 0 !== strpos( $page, 'mam' ) ) {
			return;
		}
		wp_enqueue_style( 'mam-admin', MAM_URL . 'assets/css/admin.css', array(), MAM_VERSION );
		wp_register_script( 'mam-admin', MAM_URL . 'assets/js/admin.js', array(), MAM_VERSION, true );
	}

	/* ------------------------------ Forms ------------------------------ */

	public static function page_forms() {
		if ( ! MAM_Util::can( 'mam_manage_forms' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'membrayn-audience-manager' ), 403 );
		}
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$id     = isset( $_GET['form'] ) ? absint( $_GET['form'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification

		if ( 'edit' === $action && $id ) {
			return self::page_builder( $id );
		}
		if ( 'preview' === $action && $id ) {
			return self::page_preview( $id );
		}
		if ( 'new' === $action ) {
			return self::page_new();
		}
		self::page_forms_list();
	}

	private static function page_forms_list() {
		global $wpdb;
		$forms  = MAM_Forms::all();
		$counts = $wpdb->get_results( "SELECT form_id, COUNT(*) AS c FROM {$wpdb->prefix}mam_entries GROUP BY form_id", OBJECT_K ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$io     = MAM_Plugin::module_enabled( 'import_export' );

		self::head( __( 'Forms', 'membrayn-audience-manager' ), '<a href="' . esc_url( self::url( 'mam-forms', array( 'action' => 'new' ) ) ) . '" class="page-title-action">' . esc_html__( 'Add new', 'membrayn-audience-manager' ) . '</a>' );

		if ( ! $forms ) {
			echo '<div class="mam-empty"><p>' . esc_html__( 'No forms yet. Create your first form from a template.', 'membrayn-audience-manager' ) . '</p><a class="button button-primary" href="' . esc_url( self::url( 'mam-forms', array( 'action' => 'new' ) ) ) . '">' . esc_html__( 'Create a form', 'membrayn-audience-manager' ) . '</a></div>';
		} else {
			echo '<table class="wp-list-table widefat striped"><thead><tr><th>' . esc_html__( 'Title', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Shortcode', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Status', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Entries', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Updated', 'membrayn-audience-manager' ) . '</th></tr></thead><tbody>';
			foreach ( $forms as $f ) {
				$edit = self::url( 'mam-forms', array( 'action' => 'edit', 'form' => $f->id ) );
				$ops  = array(
					'<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'membrayn-audience-manager' ) . '</a>',
					'<a href="' . esc_url( self::url( 'mam-forms', array( 'action' => 'preview', 'form' => $f->id ) ) ) . '">' . esc_html__( 'Preview', 'membrayn-audience-manager' ) . '</a>',
					'<a href="' . esc_url( self::op_url( 'duplicate', $f->id ) ) . '">' . esc_html__( 'Duplicate', 'membrayn-audience-manager' ) . '</a>',
				);
				if ( $io ) {
					$ops[] = '<a href="' . esc_url( MAM_Import_Export::export_url( $f->id ) ) . '">' . esc_html__( 'Export', 'membrayn-audience-manager' ) . '</a>';
				}
				$ops[] = '<a class="mam-danger" href="' . esc_url( self::op_url( 'delete', $f->id ) ) . '" onclick="return confirm(\'' . esc_js( __( 'Delete this form? Existing entries are kept.', 'membrayn-audience-manager' ) ) . '\')">' . esc_html__( 'Delete', 'membrayn-audience-manager' ) . '</a>';
				$cnt   = isset( $counts[ $f->id ] ) ? (int) $counts[ $f->id ]->c : 0;
				echo '<tr><td><strong><a href="' . esc_url( $edit ) . '">' . esc_html( $f->title ) . '</a></strong><div class="row-actions" style="position:static">' . implode( ' | ', $ops ) . '</div></td>'; // phpcs:ignore WordPress.Security.EscapeOutput
				echo '<td><code>[membrayn_form id="' . (int) $f->id . '"]</code></td>';
				echo '<td><span class="mam-badge mam-badge-' . esc_attr( $f->status ) . '">' . esc_html( ucfirst( $f->status ) ) . '</span></td>';
				echo '<td><a href="' . esc_url( self::url( 'mam-entries', array( 'form_id' => $f->id ) ) ) . '">' . (int) $cnt . '</a></td>';
				echo '<td>' . MAM_Util::fmt( $f->updated_at ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tbody></table>';
		}
		if ( $io ) {
			MAM_Import_Export::import_box();
		}
		self::foot();
	}

	private static function op_url( $op, $id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=mam_form_op&op=' . $op . '&id=' . (int) $id ), 'mam_form_op_' . $op . '_' . (int) $id );
	}

	private static function page_new() {
		self::head( __( 'Choose a template', 'membrayn-audience-manager' ) );
		echo '<div class="mam-templates">';
		foreach ( MAM_Templates::all() as $slug => $t ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mam-template-card">';
			wp_nonce_field( 'mam_create_form' );
			echo '<input type="hidden" name="action" value="mam_create_form"><input type="hidden" name="template" value="' . esc_attr( $slug ) . '">';
			echo '<h3>' . esc_html( $t['title'] ) . '</h3><p>' . esc_html( $t['description'] ) . '</p>';
			echo '<button class="button button-primary">' . esc_html__( 'Use this template', 'membrayn-audience-manager' ) . '</button></form>';
		}
		echo '</div>';
		self::foot();
	}

	public static function handle_create() {
		self::guard( 'mam_manage_forms', 'mam_create_form' );
		$slug = isset( $_POST['template'] ) ? sanitize_key( wp_unslash( $_POST['template'] ) ) : 'blank';
		$id   = MAM_Templates::create( $slug );
		if ( ! $id ) {
			self::back( 'mam-forms' );
		}
		self::back( 'mam-forms', array( 'action' => 'edit', 'form' => $id ) );
	}

	public static function handle_form_op() {
		$op = isset( $_GET['op'] ) ? sanitize_key( wp_unslash( $_GET['op'] ) ) : '';
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		self::guard( 'mam_manage_forms', 'mam_form_op_' . $op . '_' . $id );
		if ( 'duplicate' === $op ) {
			MAM_Forms::duplicate( $id );
			self::back( 'mam-forms', array( 'mam_msg' => 'duplicated' ) );
		}
		if ( 'delete' === $op ) {
			MAM_Forms::delete( $id );
			self::back( 'mam-forms', array( 'mam_msg' => 'deleted' ) );
		}
		self::back( 'mam-forms' );
	}

	private static function page_builder( $id ) {
		$form = MAM_Forms::get( $id );
		if ( ! $form ) {
			wp_die( esc_html__( 'Form not found.', 'membrayn-audience-manager' ) );
		}
		wp_enqueue_script( 'mam-admin' );
		wp_localize_script(
			'mam-admin',
			'MAM_ADMIN',
			array(
				'rest'       => esc_url_raw( rest_url( 'mam/v1/' ) ),
				'nonce'      => wp_create_nonce( 'wp_rest' ),
				'form'       => MAM_Rest::form_data( $form ),
				'previewUrl' => self::url( 'mam-forms', array( 'action' => 'preview', 'form' => $id ) ),
				'listUrl'    => self::url( 'mam-forms' ),
				'captchas'   => array_map(
					function ( $k, $v ) {
						return array( $k, $v['label'] );
					},
					array_keys( MAM_Captcha::providers() ),
					MAM_Captcha::providers()
				),
				'captchaReady' => MAM_Captcha::status(),
				'settingsUrl' => self::url( 'mam-settings' ),
			)
		);
		echo '<div class="wrap mam-wrap"><div id="mam-builder"><p>' . esc_html__( 'Loading builder…', 'membrayn-audience-manager' ) . '</p></div></div>';
	}

	private static function page_preview( $id ) {
		self::head( __( 'Form preview', 'membrayn-audience-manager' ), '<a class="page-title-action" href="' . esc_url( self::url( 'mam-forms', array( 'action' => 'edit', 'form' => $id ) ) ) . '">' . esc_html__( 'Back to builder', 'membrayn-audience-manager' ) . '</a>' );
		echo '<p class="description">' . esc_html__( 'Submissions from this preview are validated but not saved, and no emails are sent.', 'membrayn-audience-manager' ) . '</p>';
		echo '<div class="mam-preview">' . MAM_Renderer::render( $id, true ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::foot();
	}

	/* ------------------------------ Email log ------------------------------ */

	public static function page_email_log() {
		global $wpdb;
		if ( ! MAM_Util::can( 'mam_manage_forms' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'membrayn-audience-manager' ), 403 );
		}
		$per   = 30;
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$t     = $wpdb->prefix . 'mam_email_log';
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} ORDER BY id DESC LIMIT %d OFFSET %d", $per, ( $paged - 1 ) * $per ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		self::head( __( 'Email log', 'membrayn-audience-manager' ) );
		echo '<table class="wp-list-table widefat striped"><thead><tr><th>' . esc_html__( 'Date', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'To', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Subject', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Status', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Error', 'membrayn-audience-manager' ) . '</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No emails sent yet.', 'membrayn-audience-manager' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			echo '<tr><td>' . MAM_Util::fmt( $r->created_at ) . '</td><td>' . esc_html( $r->recipient ) . '</td><td>' . esc_html( $r->subject ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td><span class="mam-badge mam-badge-' . esc_attr( $r->status ) . '">' . esc_html( ucfirst( $r->status ) ) . '</span></td><td>' . esc_html( $r->error ) . '</td></tr>';
		}
		echo '</tbody></table>';
		self::pagination( $total, $per, $paged );
		self::foot();
	}

	public static function pagination( $total, $per, $paged ) {
		$pages = (int) ceil( $total / $per );
		if ( $pages < 2 ) {
			return;
		}
		echo '<div class="tablenav bottom"><div class="tablenav-pages">';
		echo wp_kses_post( paginate_links( array(
			'base'      => add_query_arg( 'paged', '%#%' ),
			'format'    => '',
			'current'   => $paged,
			'total'     => $pages,
			'prev_text' => '&laquo;',
			'next_text' => '&raquo;',
		) ) );
		echo '</div></div>';
	}

	/* ------------------------------ Settings ------------------------------ */

	public static function page_settings() {
		if ( ! MAM_Util::can( 'mam_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'membrayn-audience-manager' ), 403 );
		}
		$s = MAM_Settings::all();
		self::head( __( 'Settings', 'membrayn-audience-manager' ) );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mam-settings">
			<?php wp_nonce_field( 'mam_save_settings' ); ?>
			<input type="hidden" name="action" value="mam_save_settings">

			<h2><?php esc_html_e( 'Email sending', 'membrayn-audience-manager' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Shared hosting often delivers WordPress email poorly. Using an SMTP provider (Brevo, Zoho, Resend or your host) is strongly recommended.', 'membrayn-audience-manager' ); ?></p>
			<table class="form-table" role="presentation">
				<tr><th><label for="from_name"><?php esc_html_e( 'From name', 'membrayn-audience-manager' ); ?></label></th><td><input type="text" class="regular-text" id="from_name" name="from_name" value="<?php echo esc_attr( $s['from_name'] ); ?>"></td></tr>
				<tr><th><label for="from_email"><?php esc_html_e( 'From email', 'membrayn-audience-manager' ); ?></label></th><td><input type="email" class="regular-text" id="from_email" name="from_email" value="<?php echo esc_attr( $s['from_email'] ); ?>"><p class="description"><?php esc_html_e( 'Use an address on your own domain to reduce spam filtering.', 'membrayn-audience-manager' ); ?></p></td></tr>
				<tr><th><?php esc_html_e( 'Use SMTP', 'membrayn-audience-manager' ); ?></th><td><label><input type="checkbox" name="smtp_enabled" value="1" <?php checked( $s['smtp_enabled'] ); ?>> <?php esc_html_e( 'Send all site email through the SMTP server below', 'membrayn-audience-manager' ); ?></label></td></tr>
				<tr><th><label for="smtp_host"><?php esc_html_e( 'SMTP host', 'membrayn-audience-manager' ); ?></label></th><td><input type="text" class="regular-text" id="smtp_host" name="smtp_host" value="<?php echo esc_attr( $s['smtp_host'] ); ?>" placeholder="smtp-relay.brevo.com"></td></tr>
				<tr><th><label for="smtp_port"><?php esc_html_e( 'Port and encryption', 'membrayn-audience-manager' ); ?></label></th><td>
					<input type="number" id="smtp_port" name="smtp_port" value="<?php echo esc_attr( $s['smtp_port'] ); ?>" class="small-text">
					<select name="smtp_secure">
						<?php foreach ( array( 'tls' => 'TLS (587)', 'ssl' => 'SSL (465)', '' => 'None' ) as $v => $l ) : ?>
							<option value="<?php echo esc_attr( $v ); ?>" <?php selected( $s['smtp_secure'], $v ); ?>><?php echo esc_html( $l ); ?></option>
						<?php endforeach; ?>
					</select></td></tr>
				<tr><th><label for="smtp_user"><?php esc_html_e( 'Username', 'membrayn-audience-manager' ); ?></label></th><td><input type="text" class="regular-text" id="smtp_user" name="smtp_user" value="<?php echo esc_attr( $s['smtp_user'] ); ?>" autocomplete="off"></td></tr>
				<tr><th><label for="smtp_pass"><?php esc_html_e( 'Password', 'membrayn-audience-manager' ); ?></label></th><td><input type="password" class="regular-text" id="smtp_pass" name="smtp_pass" value="" autocomplete="new-password" placeholder="<?php echo $s['smtp_pass'] ? '••••••••' : ''; ?>"><p class="description"><?php esc_html_e( 'Leave blank to keep the saved password. It is stored encrypted.', 'membrayn-audience-manager' ); ?></p></td></tr>
			</table>

			<h2><?php esc_html_e( 'Spam protection', 'membrayn-audience-manager' ); ?></h2>
			<p class="description"><?php esc_html_e( 'A honeypot and timing check are always on. Cloudflare Turnstile, Google reCAPTCHA v2 and hCaptcha are optional and are chosen per form.', 'membrayn-audience-manager' ); ?></p>
			<table class="form-table" role="presentation">
				<?php foreach ( MAM_Captcha::providers() as $pk => $pv ) : ?>
					<tr><th><label for="<?php echo esc_attr( $pk ); ?>_site"><?php echo esc_html( $pv['label'] ); ?>: <?php esc_html_e( 'site key', 'membrayn-audience-manager' ); ?></label></th><td><input type="text" class="regular-text" id="<?php echo esc_attr( $pk ); ?>_site" name="<?php echo esc_attr( $pk ); ?>_site" value="<?php echo esc_attr( $s[ $pk . '_site' ] ); ?>"></td></tr>
					<tr><th><label for="<?php echo esc_attr( $pk ); ?>_secret"><?php echo esc_html( $pv['label'] ); ?>: <?php esc_html_e( 'secret key', 'membrayn-audience-manager' ); ?></label></th><td><input type="password" class="regular-text" id="<?php echo esc_attr( $pk ); ?>_secret" name="<?php echo esc_attr( $pk ); ?>_secret" value="" autocomplete="new-password" placeholder="<?php echo $s[ $pk . '_secret' ] ? '••••••••' : ''; ?>"></td></tr>
				<?php endforeach; ?>
				<tr><th><label for="rate_limit"><?php esc_html_e( 'Submissions per IP per hour', 'membrayn-audience-manager' ); ?></label></th><td><input type="number" min="0" class="small-text" id="rate_limit" name="rate_limit" value="<?php echo esc_attr( $s['rate_limit'] ); ?>"> <span class="description"><?php esc_html_e( '0 turns the limit off.', 'membrayn-audience-manager' ); ?></span></td></tr>
			</table>

			<h2><?php esc_html_e( 'Privacy and data', 'membrayn-audience-manager' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th><label for="privacy_url"><?php esc_html_e( 'Privacy notice URL', 'membrayn-audience-manager' ); ?></label></th><td><input type="url" class="regular-text" id="privacy_url" name="privacy_url" value="<?php echo esc_attr( $s['privacy_url'] ); ?>"><p class="description"><?php esc_html_e( 'Linked from consent checkboxes.', 'membrayn-audience-manager' ); ?></p></td></tr>
				<tr><th><label for="retention_days"><?php esc_html_e( 'Delete entries after (days)', 'membrayn-audience-manager' ); ?></label></th><td><input type="number" min="0" class="small-text" id="retention_days" name="retention_days" value="<?php echo esc_attr( $s['retention_days'] ); ?>"> <span class="description"><?php esc_html_e( '0 keeps entries until you delete them.', 'membrayn-audience-manager' ); ?></span></td></tr>
				<tr><th><?php esc_html_e( 'Store visitor IP', 'membrayn-audience-manager' ); ?></th><td><label><input type="checkbox" name="store_ip" value="1" <?php checked( $s['store_ip'] ); ?>> <?php esc_html_e( 'Save an anonymised IP address with each entry', 'membrayn-audience-manager' ); ?></label></td></tr>
				<tr><th><?php esc_html_e( 'On uninstall', 'membrayn-audience-manager' ); ?></th><td><label><input type="checkbox" name="delete_on_uninstall" value="1" <?php checked( $s['delete_on_uninstall'] ); ?>> <?php esc_html_e( 'Delete all plugin data (forms, entries, contacts) when the plugin is deleted', 'membrayn-audience-manager' ); ?></label></td></tr>
			</table>

			<h2><?php esc_html_e( 'WhatsApp', 'membrayn-audience-manager' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th><label for="whatsapp_number"><?php esc_html_e( 'WhatsApp number', 'membrayn-audience-manager' ); ?></label></th><td><input type="text" class="regular-text" id="whatsapp_number" name="whatsapp_number" value="<?php echo esc_attr( $s['whatsapp_number'] ); ?>" placeholder="2348012345678"><p class="description"><?php esc_html_e( 'International format, digits only (no + or spaces). Used for the confirmation-screen button and the [membrayn_whatsapp] shortcode. The visitor sends the message themselves.', 'membrayn-audience-manager' ); ?></p></td></tr>
			</table>

			<h2><?php esc_html_e( 'Branding', 'membrayn-audience-manager' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th><label for="brand_name"><?php esc_html_e( 'Menu name', 'membrayn-audience-manager' ); ?></label></th><td><input type="text" class="regular-text" id="brand_name" name="brand_name" value="<?php echo esc_attr( $s['brand_name'] ); ?>" placeholder="Audience Manager"><p class="description"><?php esc_html_e( 'Shown in the admin menu and footer, for example your agency or the client business name.', 'membrayn-audience-manager' ); ?></p></td></tr>
				<tr><th><label for="brand_logo"><?php esc_html_e( 'Menu icon URL', 'membrayn-audience-manager' ); ?></label></th><td><input type="url" class="regular-text" id="brand_logo" name="brand_logo" value="<?php echo esc_attr( $s['brand_logo'] ); ?>" placeholder="https://.../icon.svg"></td></tr>
			</table>

			<h2><?php esc_html_e( 'Updates', 'membrayn-audience-manager' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Optional private update channel from GitHub Releases. Leave blank to disable update checks entirely. Always take a backup before updating a live site.', 'membrayn-audience-manager' ); ?></p>
			<table class="form-table" role="presentation">
				<tr><th><label for="update_repo"><?php esc_html_e( 'Repository', 'membrayn-audience-manager' ); ?></label></th><td><input type="text" class="regular-text" id="update_repo" name="update_repo" value="<?php echo esc_attr( $s['update_repo'] ); ?>" placeholder="owner/repository"></td></tr>
				<tr><th><label for="update_token"><?php esc_html_e( 'Access token', 'membrayn-audience-manager' ); ?></label></th><td><input type="password" class="regular-text" id="update_token" name="update_token" value="" autocomplete="new-password" placeholder="<?php echo $s['update_token'] ? '••••••••' : ''; ?>"><p class="description"><?php esc_html_e( 'Only for private repositories. Use a fine-grained token with read-only access to that repository. Stored encrypted.', 'membrayn-audience-manager' ); ?></p></td></tr>
			</table>

			<h2><?php esc_html_e( 'Modules', 'membrayn-audience-manager' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php foreach ( MAM_Plugin::modules() as $slug => $m ) : ?>
					<tr><th><?php echo esc_html( $m['label'] ); ?></th><td><label><input type="checkbox" name="modules[<?php echo esc_attr( $slug ); ?>]" value="1" <?php checked( ! empty( $s['modules'][ $slug ] ) ); ?>> <?php echo esc_html( $m['desc'] ); ?></label></td></tr>
				<?php endforeach; ?>
			</table>

			<?php submit_button( __( 'Save settings', 'membrayn-audience-manager' ) ); ?>
		</form>

		<h2><?php esc_html_e( 'Send a test email', 'membrayn-audience-manager' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'mam_test_email' ); ?>
			<input type="hidden" name="action" value="mam_test_email">
			<input type="email" name="to" class="regular-text" value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>" required>
			<?php submit_button( __( 'Send test', 'membrayn-audience-manager' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
		self::foot();
	}

	public static function handle_settings() {
		self::guard( 'mam_manage_settings', 'mam_save_settings' );
		$in = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- verified in guard().
		$g  = function ( $k ) use ( $in ) {
			return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? (string) $in[ $k ] : '';
		};

		$mods = array();
		foreach ( array_keys( MAM_Plugin::modules() ) as $slug ) {
			$mods[ $slug ] = ( isset( $in['modules'] ) && is_array( $in['modules'] ) && ! empty( $in['modules'][ $slug ] ) ) ? 1 : 0;
		}

		$new = array(
			'from_name'           => sanitize_text_field( $g( 'from_name' ) ),
			'from_email'          => sanitize_email( $g( 'from_email' ) ),
			'smtp_enabled'        => '1' === $g( 'smtp_enabled' ) ? 1 : 0,
			'smtp_host'           => sanitize_text_field( $g( 'smtp_host' ) ),
			'smtp_port'           => max( 1, min( 65535, (int) $g( 'smtp_port' ) ) ),
			'smtp_secure'         => in_array( $g( 'smtp_secure' ), array( 'tls', 'ssl' ), true ) ? $g( 'smtp_secure' ) : '',
			'smtp_user'           => sanitize_text_field( $g( 'smtp_user' ) ),
			'rate_limit'          => max( 0, (int) $g( 'rate_limit' ) ),
			'privacy_url'         => esc_url_raw( $g( 'privacy_url' ) ),
			'retention_days'      => max( 0, (int) $g( 'retention_days' ) ),
			'store_ip'            => '1' === $g( 'store_ip' ) ? 1 : 0,
			'delete_on_uninstall' => '1' === $g( 'delete_on_uninstall' ) ? 1 : 0,
			'modules'             => $mods,
			'whatsapp_number'     => preg_replace( '/\D/', '', $g( 'whatsapp_number' ) ),
			'brand_name'          => sanitize_text_field( $g( 'brand_name' ) ),
			'brand_logo'          => esc_url_raw( $g( 'brand_logo' ) ),
			'update_repo'         => preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', trim( $g( 'update_repo' ) ) ) ? trim( $g( 'update_repo' ) ) : '',
		);
		// Secrets: blank keeps the saved value.
		if ( '' !== $g( 'smtp_pass' ) ) {
			$new['smtp_pass'] = MAM_Crypto::encrypt( $g( 'smtp_pass' ) );
		}
		foreach ( array_keys( MAM_Captcha::providers() ) as $pk ) {
			$new[ $pk . '_site' ] = sanitize_text_field( $g( $pk . '_site' ) );
			if ( '' !== $g( $pk . '_secret' ) ) {
				$new[ $pk . '_secret' ] = MAM_Crypto::encrypt( sanitize_text_field( $g( $pk . '_secret' ) ) );
			}
		}
		if ( '' !== $g( 'update_token' ) ) {
			$new['update_token'] = MAM_Crypto::encrypt( sanitize_text_field( $g( 'update_token' ) ) );
		}
		MAM_Settings::update( $new );
		delete_transient( 'mam_release' ); // Re-check updates with the new repository or token.
		self::back( 'mam-settings', array( 'mam_msg' => 'saved' ) );
	}

	public static function handle_test_email() {
		self::guard( 'mam_manage_settings', 'mam_test_email' );
		$to = isset( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : '';
		if ( ! is_email( $to ) ) {
			self::back( 'mam-settings', array( 'mam_msg' => 'test_fail' ) );
		}
		$ok = MAM_Mailer::send( $to, __( 'Membrayn Audience Manager test email', 'membrayn-audience-manager' ), '<p>' . esc_html__( 'This is a test email. If you can read it, sending works.', 'membrayn-audience-manager' ) . '</p>' );
		self::back( 'mam-settings', array( 'mam_msg' => $ok ? 'test_ok' : 'test_fail' ) );
	}
}
