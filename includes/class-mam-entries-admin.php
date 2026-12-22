<?php
defined( 'ABSPATH' ) || exit;

/**
 * Admin: entries inbox, entry detail, contacts and CSV export.
 */
class MAM_Entries_Admin {

	const PER_PAGE = 20;

	public static function init() {
		add_action( 'admin_post_mam_entries_bulk', array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_mam_entry_update', array( __CLASS__, 'handle_update' ) );
		add_action( 'admin_post_mam_entry_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_mam_add_note', array( __CLASS__, 'handle_note' ) );
		add_action( 'admin_post_mam_export_csv', array( __CLASS__, 'handle_csv' ) );
		add_action( 'admin_post_mam_contact_save', array( __CLASS__, 'handle_contact_save' ) );
		add_action( 'admin_post_mam_contact_delete', array( __CLASS__, 'handle_contact_delete' ) );
	}

	private static function check_view() {
		if ( ! MAM_Util::can( 'mam_manage_entries' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'membrayn-audience-manager' ), 403 );
		}
	}

	private static function post_form_open( $action, $nonce ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( $nonce );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
	}

	/* ------------------------------ Query ------------------------------ */

	/** Read and sanitise list filters from the query string. */
	private static function filters() {
		$g = function ( $k ) {
			return isset( $_GET[ $k ] ) && is_scalar( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		};
		$status = $g( 'status' );
		return array(
			'form_id' => absint( $g( 'form_id' ) ),
			'status'  => isset( MAM_Util::statuses()[ $status ] ) ? $status : '',
			's'       => $g( 's' ),
		);
	}

	private static function where( $f ) {
		global $wpdb;
		$where = array( '1=1' );
		$args  = array();
		if ( $f['form_id'] ) {
			$where[] = 'e.form_id = %d';
			$args[]  = $f['form_id'];
		}
		if ( $f['status'] ) {
			$where[] = 'e.status = %s';
			$args[]  = $f['status'];
		} else {
			$where[] = "e.status <> 'spam'";
		}
		if ( '' !== $f['s'] ) {
			$like    = '%' . $wpdb->esc_like( $f['s'] ) . '%';
			$where[] = '(e.data LIKE %s OR c.email LIKE %s OR c.name LIKE %s)';
			array_push( $args, $like, $like, $like );
		}
		return array( implode( ' AND ', $where ), $args );
	}

	/* ------------------------------ Entries ------------------------------ */

	public static function page_entries() {
		self::check_view();
		$eid = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $eid ) {
			return self::page_entry( $eid );
		}
		global $wpdb;
		$p        = $wpdb->prefix . 'mam_';
		$f        = self::filters();
		list( $w, $args ) = self::where( $f );
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$join     = "FROM {$p}entries e LEFT JOIN {$p}contacts c ON c.id = e.contact_id WHERE $w";
		$total    = (int) $wpdb->get_var( $args ? $wpdb->prepare( "SELECT COUNT(*) $join", $args ) : "SELECT COUNT(*) $join" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$qargs    = array_merge( $args, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) );
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT e.*, c.name AS c_name, c.email AS c_email $join ORDER BY e.id DESC LIMIT %d OFFSET %d", $qargs ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$forms    = MAM_Forms::all();
		$ftitle   = array();
		foreach ( $forms as $fm ) {
			$ftitle[ $fm->id ] = $fm->title;
		}
		$csv = wp_nonce_url( add_query_arg( array_filter( $f ), admin_url( 'admin-post.php?action=mam_export_csv' ) ), 'mam_export_csv' );

		MAM_Admin::head( __( 'Entries', 'membrayn-audience-manager' ), '<a class="page-title-action" href="' . esc_url( $csv ) . '">' . esc_html__( 'Export CSV', 'membrayn-audience-manager' ) . '</a>' );

		// Filters.
		echo '<form method="get" class="mam-filters"><input type="hidden" name="page" value="mam-entries">';
		echo '<select name="form_id"><option value="0">' . esc_html__( 'All forms', 'membrayn-audience-manager' ) . '</option>';
		foreach ( $ftitle as $id => $t ) {
			echo '<option value="' . (int) $id . '"' . selected( $f['form_id'], $id, false ) . '>' . esc_html( $t ) . '</option>';
		}
		echo '</select> <select name="status"><option value="">' . esc_html__( 'All statuses (excluding spam)', 'membrayn-audience-manager' ) . '</option>';
		foreach ( MAM_Util::statuses() as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $f['status'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select> <input type="search" name="s" value="' . esc_attr( $f['s'] ) . '" placeholder="' . esc_attr__( 'Search entries…', 'membrayn-audience-manager' ) . '"> <button class="button">' . esc_html__( 'Filter', 'membrayn-audience-manager' ) . '</button></form>';

		self::post_form_open( 'mam_entries_bulk', 'mam_entries_bulk' );
		echo '<div class="tablenav top"><select name="bulk"><option value="">' . esc_html__( 'Bulk actions', 'membrayn-audience-manager' ) . '</option>';
		foreach ( MAM_Util::statuses() as $k => $l ) {
			/* translators: %s: status label */
			echo '<option value="status:' . esc_attr( $k ) . '">' . esc_html( sprintf( __( 'Mark as %s', 'membrayn-audience-manager' ), $l ) ) . '</option>';
		}
		echo '<option value="delete">' . esc_html__( 'Delete', 'membrayn-audience-manager' ) . '</option></select> <button class="button">' . esc_html__( 'Apply', 'membrayn-audience-manager' ) . '</button></div>';

		echo '<table class="wp-list-table widefat striped"><thead><tr><td class="check-column"><input type="checkbox" onclick="document.querySelectorAll(\'.mam-cb\').forEach(function(c){c.checked=this.checked}.bind(this))"></td><th>' . esc_html__( 'Entry', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Contact', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Form', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Status', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Assigned', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Received', 'membrayn-audience-manager' ) . '</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No entries found.', 'membrayn-audience-manager' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$link  = MAM_Admin::url( 'mam-entries', array( 'entry' => $r->id ) );
			$who   = $r->c_name ? $r->c_name : ( $r->c_email ? $r->c_email : '—' );
			$user  = $r->assigned_to ? get_userdata( $r->assigned_to ) : null;
			$new   = 'new' === $r->status ? ' class="mam-unread"' : '';
			echo '<tr' . $new . '><th class="check-column"><input type="checkbox" class="mam-cb" name="ids[]" value="' . (int) $r->id . '"></th>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td><a href="' . esc_url( $link ) . '"><strong>#' . (int) $r->id . '</strong></a></td>';
			echo '<td>' . esc_html( $who ) . ( $r->c_email && $r->c_name ? '<br><small>' . esc_html( $r->c_email ) . '</small>' : '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td>' . esc_html( isset( $ftitle[ $r->form_id ] ) ? $ftitle[ $r->form_id ] : __( '(deleted form)', 'membrayn-audience-manager' ) ) . '</td>';
			echo '<td>' . self::badge( $r->status ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td>' . esc_html( $user ? $user->display_name : '—' ) . '</td>';
			echo '<td>' . MAM_Util::fmt( $r->created_at ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table></form>';
		MAM_Admin::pagination( $total, self::PER_PAGE, $paged );
		MAM_Admin::foot();
	}

	private static function badge( $status ) {
		$l = MAM_Util::statuses();
		return '<span class="mam-badge mam-badge-' . esc_attr( $status ) . '">' . esc_html( isset( $l[ $status ] ) ? $l[ $status ] : $status ) . '</span>';
	}

	/* ----------------------------- Entry detail ----------------------------- */

	private static function page_entry( $id ) {
		global $wpdb;
		$e = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mam_entries WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $e ) {
			wp_die( esc_html__( 'Entry not found.', 'membrayn-audience-manager' ) );
		}
		$form    = MAM_Forms::get( $e->form_id );
		$contact = $e->contact_id ? MAM_Contacts::get( $e->contact_id ) : null;
		$rows    = json_decode( (string) $e->data, true );
		$meta    = json_decode( (string) $e->meta, true );
		$users   = get_users( array( 'capability' => 'mam_manage_entries', 'orderby' => 'display_name' ) );

		MAM_Admin::head(
			/* translators: %d: entry id */
			sprintf( __( 'Entry #%d', 'membrayn-audience-manager' ), $e->id ),
			'<a class="page-title-action" href="' . esc_url( MAM_Admin::url( 'mam-entries' ) ) . '">' . esc_html__( 'Back to entries', 'membrayn-audience-manager' ) . '</a>'
		);
		echo '<div class="mam-detail"><div class="mam-detail-main">';
		echo '<div class="mam-card"><h2>' . esc_html( $form ? $form->title : __( '(deleted form)', 'membrayn-audience-manager' ) ) . '</h2><table class="mam-kv">';
		foreach ( (array) $rows as $r ) {
			$cell = nl2br( esc_html( isset( $r['value'] ) ? MAM_Util::flat( $r['value'] ) : '' ) );
			if ( ! empty( $r['file']['path'] ) && isset( $r['id'] ) ) {
				$cell = '<a href="' . esc_url( MAM_Uploads::download_url( $e->id, $r['id'] ) ) . '">' . esc_html( $r['file']['name'] ) . '</a> <small>(' . esc_html( size_format( (int) $r['file']['size'] ) ) . ')</small>';
			}
			echo '<tr><th>' . esc_html( isset( $r['label'] ) ? $r['label'] : '' ) . '</th><td>' . $cell . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</table></div>';

		echo '<div class="mam-card"><h2>' . esc_html__( 'Notes and activity', 'membrayn-audience-manager' ) . '</h2>';
		self::post_form_open( 'mam_add_note', 'mam_add_note' );
		echo '<input type="hidden" name="entry_id" value="' . (int) $e->id . '"><input type="hidden" name="contact_id" value="' . (int) $e->contact_id . '">';
		echo '<textarea name="note" rows="3" class="large-text" placeholder="' . esc_attr__( 'Add an internal note…', 'membrayn-audience-manager' ) . '" required></textarea><p><button class="button">' . esc_html__( 'Add note', 'membrayn-audience-manager' ) . '</button></p></form>';
		self::timeline( MAM_Activity::timeline( 0, $e->id ) );
		echo '</div></div>';

		echo '<div class="mam-detail-side"><div class="mam-card"><h2>' . esc_html__( 'Details', 'membrayn-audience-manager' ) . '</h2>';
		self::post_form_open( 'mam_entry_update', 'mam_entry_update' );
		echo '<input type="hidden" name="entry_id" value="' . (int) $e->id . '">';
		echo '<p><label>' . esc_html__( 'Status', 'membrayn-audience-manager' ) . '<br><select name="status">';
		foreach ( MAM_Util::statuses() as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $e->status, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label></p><p><label>' . esc_html__( 'Assigned to', 'membrayn-audience-manager' ) . '<br><select name="assigned_to"><option value="0">' . esc_html__( 'Unassigned', 'membrayn-audience-manager' ) . '</option>';
		foreach ( $users as $u ) {
			echo '<option value="' . (int) $u->ID . '"' . selected( (int) $e->assigned_to, (int) $u->ID, false ) . '>' . esc_html( $u->display_name ) . '</option>';
		}
		echo '</select></label></p><p><button class="button button-primary">' . esc_html__( 'Update', 'membrayn-audience-manager' ) . '</button></p></form>';
		echo '<p><strong>' . esc_html__( 'Received', 'membrayn-audience-manager' ) . '</strong><br>' . MAM_Util::fmt( $e->created_at ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( $contact ) {
			echo '<p><strong>' . esc_html__( 'Contact', 'membrayn-audience-manager' ) . '</strong><br><a href="' . esc_url( MAM_Admin::url( 'mam-contacts', array( 'contact' => $contact->id ) ) ) . '">' . esc_html( $contact->name ? $contact->name : $contact->email ) . '</a></p>';
		}
		if ( ! empty( $meta['url'] ) ) {
			echo '<p><strong>' . esc_html__( 'Source page', 'membrayn-audience-manager' ) . '</strong><br><a href="' . esc_url( $meta['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $meta['url'] ) . '</a></p>';
		}
		if ( ! empty( $meta['ip'] ) ) {
			echo '<p><strong>IP</strong><br>' . esc_html( $meta['ip'] ) . '</p>';
		}
		$del = wp_nonce_url( admin_url( 'admin-post.php?action=mam_entry_delete&entry_id=' . (int) $e->id ), 'mam_entry_delete_' . (int) $e->id );
		echo '<p><a class="mam-danger" href="' . esc_url( $del ) . '" onclick="return confirm(\'' . esc_js( __( 'Delete this entry permanently?', 'membrayn-audience-manager' ) ) . '\')">' . esc_html__( 'Delete entry', 'membrayn-audience-manager' ) . '</a></p>';
		echo '</div></div></div>';
		MAM_Admin::foot();
	}

	private static function timeline( $items ) {
		if ( ! $items ) {
			echo '<p class="description">' . esc_html__( 'No activity yet.', 'membrayn-audience-manager' ) . '</p>';
			return;
		}
		echo '<ul class="mam-timeline">';
		foreach ( $items as $a ) {
			$u = $a->user_id ? get_userdata( $a->user_id ) : null;
			echo '<li class="mam-t-' . esc_attr( $a->type ) . '"><div>' . nl2br( esc_html( $a->message ) ) . '</div><small>' . MAM_Util::fmt( $a->created_at ) . ( $u ? ' · ' . esc_html( $u->display_name ) : '' ) . '</small></li>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</ul>';
	}

	/* ------------------------------ Handlers ------------------------------ */

	public static function handle_bulk() {
		MAM_Admin::guard( 'mam_manage_entries', 'mam_entries_bulk' );
		global $wpdb;
		$bulk = isset( $_POST['bulk'] ) ? sanitize_text_field( wp_unslash( $_POST['bulk'] ) ) : '';
		$ids  = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_map( 'absint', wp_unslash( $_POST['ids'] ) ) : array();
		$ids  = array_filter( $ids );
		if ( $ids && 'delete' === $bulk ) {
			foreach ( $ids as $id ) {
				self::delete_entry( $id );
			}
			MAM_Admin::back( 'mam-entries', array( 'mam_msg' => 'deleted' ) );
		}
		if ( $ids && 0 === strpos( $bulk, 'status:' ) ) {
			$st = substr( $bulk, 7 );
			if ( isset( MAM_Util::statuses()[ $st ] ) ) {
				foreach ( $ids as $id ) {
					$wpdb->update( $wpdb->prefix . 'mam_entries', array( 'status' => $st ), array( 'id' => $id ) );
				}
				MAM_Admin::back( 'mam-entries', array( 'mam_msg' => 'updated' ) );
			}
		}
		MAM_Admin::back( 'mam-entries' );
	}

	private static function delete_entry( $id ) {
		global $wpdb;
		MAM_Uploads::delete_for_entries( array( $id ) );
		$p = $wpdb->prefix . 'mam_';
		$wpdb->delete( $p . 'entries', array( 'id' => (int) $id ) );
		$wpdb->delete( $p . 'activity', array( 'entry_id' => (int) $id ) );
		$wpdb->delete( $p . 'email_log', array( 'entry_id' => (int) $id ) );
		$wpdb->delete( $p . 'webhook_log', array( 'entry_id' => (int) $id ) );
	}

	public static function handle_delete() {
		$id = isset( $_GET['entry_id'] ) ? absint( $_GET['entry_id'] ) : 0;
		MAM_Admin::guard( 'mam_manage_entries', 'mam_entry_delete_' . $id );
		self::delete_entry( $id );
		MAM_Admin::back( 'mam-entries', array( 'mam_msg' => 'deleted' ) );
	}

	public static function handle_update() {
		MAM_Admin::guard( 'mam_manage_entries', 'mam_entry_update' );
		global $wpdb;
		$id = isset( $_POST['entry_id'] ) ? absint( $_POST['entry_id'] ) : 0;
		$e  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mam_entries WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $e ) {
			MAM_Admin::back( 'mam-entries' );
		}
		$status   = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : $e->status;
		$assigned = isset( $_POST['assigned_to'] ) ? absint( $_POST['assigned_to'] ) : 0;
		if ( ! isset( MAM_Util::statuses()[ $status ] ) ) {
			$status = $e->status;
		}
		if ( $assigned && ! user_can( $assigned, 'mam_manage_entries' ) && ! user_can( $assigned, 'manage_options' ) ) {
			$assigned = 0;
		}
		$wpdb->update( $wpdb->prefix . 'mam_entries', array( 'status' => $status, 'assigned_to' => $assigned ), array( 'id' => $id ) );
		$labels = MAM_Util::statuses();
		if ( $status !== $e->status ) {
			/* translators: %s: status label */
			MAM_Activity::add( 'status', sprintf( __( 'Status changed to %s', 'membrayn-audience-manager' ), $labels[ $status ] ), $e->contact_id, $id, get_current_user_id() );
		}
		if ( (int) $assigned !== (int) $e->assigned_to ) {
			$u = $assigned ? get_userdata( $assigned ) : null;
			/* translators: %s: user name */
			MAM_Activity::add( 'assign', $u ? sprintf( __( 'Assigned to %s', 'membrayn-audience-manager' ), $u->display_name ) : __( 'Unassigned', 'membrayn-audience-manager' ), $e->contact_id, $id, get_current_user_id() );
		}
		MAM_Admin::back( 'mam-entries', array( 'entry' => $id, 'mam_msg' => 'updated' ) );
	}

	public static function handle_note() {
		MAM_Admin::guard( 'mam_manage_entries', 'mam_add_note' );
		$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$eid  = isset( $_POST['entry_id'] ) ? absint( $_POST['entry_id'] ) : 0;
		$cid  = isset( $_POST['contact_id'] ) ? absint( $_POST['contact_id'] ) : 0;
		if ( '' !== $note && ( $eid || $cid ) ) {
			MAM_Activity::add( 'note', $note, $cid, $eid, get_current_user_id() );
		}
		if ( $eid ) {
			MAM_Admin::back( 'mam-entries', array( 'entry' => $eid, 'mam_msg' => 'saved' ) );
		}
		MAM_Admin::back( 'mam-contacts', array( 'contact' => $cid, 'mam_msg' => 'saved' ) );
	}

	/** CSV export of the current filter. Cells are protected against formula injection. */
	public static function handle_csv() {
		MAM_Admin::guard( 'mam_manage_entries', 'mam_export_csv' );
		global $wpdb;
		$p = $wpdb->prefix . 'mam_';
		$f = self::filters();
		list( $w, $args ) = self::where( $f );
		$sql = "SELECT e.*, c.name AS c_name, c.email AS c_email FROM {$p}entries e LEFT JOIN {$p}contacts c ON c.id = e.contact_id WHERE $w ORDER BY e.id DESC LIMIT 10000";
		$rows = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQL

		$titles = array();
		foreach ( MAM_Forms::all() as $fm ) {
			$titles[ $fm->id ] = $fm->title;
		}
		$data    = array();
		$columns = array();
		foreach ( $rows as $r ) {
			$line = array(
				'Entry ID' => $r->id,
				'Form'     => isset( $titles[ $r->form_id ] ) ? $titles[ $r->form_id ] : '',
				'Status'   => $r->status,
				'Received (UTC)' => $r->created_at,
			);
			foreach ( (array) json_decode( (string) $r->data, true ) as $fv ) {
				$label = isset( $fv['label'] ) ? (string) $fv['label'] : '';
				if ( '' === $label ) {
					continue;
				}
				$line[ $label ] = isset( $fv['value'] ) ? MAM_Util::flat( $fv['value'] ) : '';
			}
			foreach ( array_keys( $line ) as $k ) {
				$columns[ $k ] = 1;
			}
			$data[] = $line;
		}
		$columns = array_keys( $columns );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="membrayn-entries-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // UTF-8 BOM so Excel reads accents correctly.
		fputcsv( $out, array_map( array( 'MAM_Util', 'csv_cell' ), $columns ) );
		foreach ( $data as $line ) {
			$row = array();
			foreach ( $columns as $c ) {
				$row[] = MAM_Util::csv_cell( isset( $line[ $c ] ) ? $line[ $c ] : '' );
			}
			fputcsv( $out, $row );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/* ------------------------------ Contacts ------------------------------ */

	public static function page_contacts() {
		self::check_view();
		global $wpdb;
		$cid = isset( $_GET['contact'] ) ? absint( $_GET['contact'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $cid ) {
			return self::page_contact( $cid );
		}
		$p      = $wpdb->prefix . 'mam_';
		$s      = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$where  = '1=1';
		$args   = array();
		if ( '' !== $s ) {
			$like  = '%' . $wpdb->esc_like( $s ) . '%';
			$where = '(c.email LIKE %s OR c.name LIKE %s OR c.phone LIKE %s OR c.tags LIKE %s)';
			$args  = array( $like, $like, $like, $like );
		}
		$total = (int) $wpdb->get_var( $args ? $wpdb->prepare( "SELECT COUNT(*) FROM {$p}contacts c WHERE $where", $args ) : "SELECT COUNT(*) FROM {$p}contacts c WHERE $where" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$q     = array_merge( $args, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT c.*, (SELECT COUNT(*) FROM {$p}entries e WHERE e.contact_id = c.id) AS entry_count FROM {$p}contacts c WHERE $where ORDER BY c.updated_at DESC LIMIT %d OFFSET %d", $q ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		MAM_Admin::head( __( 'Contacts', 'membrayn-audience-manager' ) );
		echo '<form method="get" class="mam-filters"><input type="hidden" name="page" value="mam-contacts"><input type="search" name="s" value="' . esc_attr( $s ) . '" placeholder="' . esc_attr__( 'Search contacts…', 'membrayn-audience-manager' ) . '"> <button class="button">' . esc_html__( 'Search', 'membrayn-audience-manager' ) . '</button></form>';
		echo '<table class="wp-list-table widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Email', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Phone', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Tags', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Entries', 'membrayn-audience-manager' ) . '</th><th>' . esc_html__( 'Last activity', 'membrayn-audience-manager' ) . '</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No contacts yet. They are created automatically from submissions that include an email address.', 'membrayn-audience-manager' ) . '</td></tr>';
		}
		foreach ( $rows as $c ) {
			$link = MAM_Admin::url( 'mam-contacts', array( 'contact' => $c->id ) );
			echo '<tr><td><a href="' . esc_url( $link ) . '"><strong>' . esc_html( $c->name ? $c->name : '—' ) . '</strong></a></td><td>' . esc_html( $c->email ) . '</td><td>' . esc_html( $c->phone ) . '</td><td>' . esc_html( $c->tags ) . '</td><td>' . (int) $c->entry_count . '</td><td>' . MAM_Util::fmt( $c->updated_at ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table>';
		MAM_Admin::pagination( $total, self::PER_PAGE, $paged );
		MAM_Admin::foot();
	}

	private static function page_contact( $id ) {
		global $wpdb;
		$c = MAM_Contacts::get( $id );
		if ( ! $c ) {
			wp_die( esc_html__( 'Contact not found.', 'membrayn-audience-manager' ) );
		}
		$entries = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mam_entries WHERE contact_id = %d ORDER BY id DESC", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		MAM_Admin::head( $c->name ? $c->name : $c->email, '<a class="page-title-action" href="' . esc_url( MAM_Admin::url( 'mam-contacts' ) ) . '">' . esc_html__( 'Back to contacts', 'membrayn-audience-manager' ) . '</a>' );
		echo '<div class="mam-detail"><div class="mam-detail-main">';

		echo '<div class="mam-card"><h2>' . esc_html__( 'Entries', 'membrayn-audience-manager' ) . '</h2>';
		if ( ! $entries ) {
			echo '<p class="description">' . esc_html__( 'No entries.', 'membrayn-audience-manager' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><tbody>';
			foreach ( $entries as $e ) {
				$form = MAM_Forms::get( $e->form_id );
				echo '<tr><td><a href="' . esc_url( MAM_Admin::url( 'mam-entries', array( 'entry' => $e->id ) ) ) . '">#' . (int) $e->id . '</a></td><td>' . esc_html( $form ? $form->title : '—' ) . '</td><td>' . self::badge( $e->status ) . '</td><td>' . MAM_Util::fmt( $e->created_at ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tbody></table>';
		}
		echo '</div>';

		echo '<div class="mam-card"><h2>' . esc_html__( 'Notes and timeline', 'membrayn-audience-manager' ) . '</h2>';
		self::post_form_open( 'mam_add_note', 'mam_add_note' );
		echo '<input type="hidden" name="contact_id" value="' . (int) $id . '"><input type="hidden" name="entry_id" value="0">';
		echo '<textarea name="note" rows="3" class="large-text" placeholder="' . esc_attr__( 'Add an internal note…', 'membrayn-audience-manager' ) . '" required></textarea><p><button class="button">' . esc_html__( 'Add note', 'membrayn-audience-manager' ) . '</button></p></form>';
		self::timeline( MAM_Activity::timeline( $id, 0 ) );
		echo '</div></div>';

		echo '<div class="mam-detail-side"><div class="mam-card"><h2>' . esc_html__( 'Profile', 'membrayn-audience-manager' ) . '</h2>';
		self::post_form_open( 'mam_contact_save', 'mam_contact_save' );
		echo '<input type="hidden" name="contact_id" value="' . (int) $id . '">';
		echo '<p><label>' . esc_html__( 'Name', 'membrayn-audience-manager' ) . '<br><input type="text" name="name" class="widefat" value="' . esc_attr( $c->name ) . '"></label></p>';
		echo '<p><label>' . esc_html__( 'Email', 'membrayn-audience-manager' ) . '<br><input type="text" class="widefat" value="' . esc_attr( $c->email ) . '" readonly></label></p>';
		echo '<p><label>' . esc_html__( 'Phone', 'membrayn-audience-manager' ) . '<br><input type="text" name="phone" class="widefat" value="' . esc_attr( $c->phone ) . '"></label></p>';
		echo '<p><label>' . esc_html__( 'Tags (comma separated)', 'membrayn-audience-manager' ) . '<br><input type="text" name="tags" class="widefat" value="' . esc_attr( $c->tags ) . '"></label></p>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'membrayn-audience-manager' ) . '</button></p></form>';
		echo '<p class="description">' . esc_html__( 'Created', 'membrayn-audience-manager' ) . ': ' . MAM_Util::fmt( $c->created_at ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		$del = wp_nonce_url( admin_url( 'admin-post.php?action=mam_contact_delete&contact_id=' . (int) $id ), 'mam_contact_delete_' . (int) $id );
		echo '<p><a class="mam-danger" href="' . esc_url( $del ) . '" onclick="return confirm(\'' . esc_js( __( 'Delete this contact and all their entries permanently?', 'membrayn-audience-manager' ) ) . '\')">' . esc_html__( 'Delete contact and data', 'membrayn-audience-manager' ) . '</a></p>';
		echo '</div></div></div>';
		MAM_Admin::foot();
	}

	public static function handle_contact_save() {
		MAM_Admin::guard( 'mam_manage_entries', 'mam_contact_save' );
		global $wpdb;
		$id   = isset( $_POST['contact_id'] ) ? absint( $_POST['contact_id'] ) : 0;
		$tags = isset( $_POST['tags'] ) ? sanitize_text_field( wp_unslash( $_POST['tags'] ) ) : '';
		$tags = implode( ', ', array_filter( array_map( 'trim', explode( ',', $tags ) ) ) );
		$wpdb->update(
			$wpdb->prefix . 'mam_contacts',
			array(
				'name'       => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
				'phone'      => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
				'tags'       => mb_substr( $tags, 0, 255 ),
				'updated_at' => MAM_Util::now(),
			),
			array( 'id' => $id )
		);
		MAM_Admin::back( 'mam-contacts', array( 'contact' => $id, 'mam_msg' => 'saved' ) );
	}

	public static function handle_contact_delete() {
		$id = isset( $_GET['contact_id'] ) ? absint( $_GET['contact_id'] ) : 0;
		MAM_Admin::guard( 'mam_manage_entries', 'mam_contact_delete_' . $id );
		MAM_Contacts::erase( $id );
		MAM_Admin::back( 'mam-contacts', array( 'mam_msg' => 'deleted' ) );
	}
}
