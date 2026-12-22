<?php
defined( 'ABSPATH' ) || exit;

/**
 * Optional module: dashboard with totals, trend and recent entries.
 */
class MAM_Dashboard {

	public static function init() {
		// Menu registration happens in MAM_Admin; nothing else to hook.
	}

	public static function render() {
		if ( ! MAM_Util::can( 'mam_manage_entries' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'membrayn-audience-manager' ), 403 );
		}
		global $wpdb;
		$p   = $wpdb->prefix . 'mam_';
		$now = time();

		$total   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}entries WHERE status <> 'spam'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$new     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}entries WHERE status = 'new'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$week    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}entries WHERE status <> 'spam' AND created_at >= %s", gmdate( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$people  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}contacts" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$nforms  = MAM_Forms::count();

		// 14-day trend, bucketed by the site's local date.
		$since  = gmdate( 'Y-m-d H:i:s', $now - 15 * DAY_IN_SECONDS );
		$stamps = $wpdb->get_col( $wpdb->prepare( "SELECT created_at FROM {$p}entries WHERE status <> 'spam' AND created_at >= %s", $since ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$days   = array();
		for ( $i = 13; $i >= 0; $i-- ) {
			$days[ wp_date( 'Y-m-d', $now - $i * DAY_IN_SECONDS ) ] = 0;
		}
		foreach ( $stamps as $s ) {
			$d = get_date_from_gmt( $s, 'Y-m-d' );
			if ( isset( $days[ $d ] ) ) {
				$days[ $d ]++;
			}
		}
		$max = max( 1, max( $days ) );

		$per_form = $wpdb->get_results( "SELECT f.id, f.title, COUNT(e.id) AS c FROM {$p}forms f LEFT JOIN {$p}entries e ON e.form_id = f.id AND e.status <> 'spam' GROUP BY f.id, f.title ORDER BY c DESC" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$recent   = $wpdb->get_results( "SELECT e.*, c.name AS c_name, c.email AS c_email FROM {$p}entries e LEFT JOIN {$p}contacts c ON c.id = e.contact_id WHERE e.status <> 'spam' ORDER BY e.id DESC LIMIT 8" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		MAM_Admin::head( __( 'Dashboard', 'membrayn-audience-manager' ) );

		$stats = array(
			__( 'Forms', 'membrayn-audience-manager' )         => $nforms,
			__( 'Entries', 'membrayn-audience-manager' )       => $total,
			__( 'New (unread)', 'membrayn-audience-manager' )  => $new,
			__( 'Last 7 days', 'membrayn-audience-manager' )   => $week,
			__( 'Contacts', 'membrayn-audience-manager' )      => $people,
		);
		echo '<div class="mam-stats">';
		foreach ( $stats as $label => $n ) {
			echo '<div class="mam-stat"><div class="mam-stat-n">' . (int) $n . '</div><div class="mam-stat-l">' . esc_html( $label ) . '</div></div>';
		}
		echo '</div>';

		echo '<div class="mam-card"><h2>' . esc_html__( 'Entries, last 14 days', 'membrayn-audience-manager' ) . '</h2><div class="mam-bars" role="img" aria-label="' . esc_attr__( 'Bar chart of entries per day for the last 14 days', 'membrayn-audience-manager' ) . '">';
		foreach ( $days as $d => $n ) {
			$h = $n ? max( 4, (int) round( $n / $max * 100 ) ) : 2;
			echo '<div class="mam-bar" title="' . esc_attr( $d . ': ' . $n ) . '"><span style="height:' . (int) $h . '%"></span><small>' . esc_html( substr( $d, 8 ) ) . '</small></div>';
		}
		echo '</div></div>';

		echo '<div class="mam-cols"><div class="mam-card"><h2>' . esc_html__( 'Recent entries', 'membrayn-audience-manager' ) . '</h2>';
		if ( ! $recent ) {
			echo '<p class="description">' . esc_html__( 'No entries yet.', 'membrayn-audience-manager' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><tbody>';
			foreach ( $recent as $r ) {
				$who = $r->c_name ? $r->c_name : ( $r->c_email ? $r->c_email : '—' );
				echo '<tr><td><a href="' . esc_url( MAM_Admin::url( 'mam-entries', array( 'entry' => $r->id ) ) ) . '">#' . (int) $r->id . '</a></td><td>' . esc_html( $who ) . '</td><td>' . MAM_Util::fmt( $r->created_at ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tbody></table>';
		}
		echo '</div><div class="mam-card"><h2>' . esc_html__( 'Entries by form', 'membrayn-audience-manager' ) . '</h2>';
		if ( ! $per_form ) {
			echo '<p class="description">' . esc_html__( 'No forms yet.', 'membrayn-audience-manager' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><tbody>';
			foreach ( $per_form as $f ) {
				echo '<tr><td>' . esc_html( $f->title ) . '</td><td>' . (int) $f->c . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div></div>';
		MAM_Admin::foot();
	}
}
