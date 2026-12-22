<?php
defined( 'ABSPATH' ) || exit;

/**
 * Contacts: one row per person, deduplicated by email. Entries link to a contact,
 * and later modules (payments, bookings, CRM) attach to the same contact.
 */
class MAM_Contacts {

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mam_contacts';
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function by_email( $email ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE email = %s', strtolower( $email ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Create or update a contact from a submission. Existing non-empty values
	 * are kept unless the submission provides a new one.
	 *
	 * @return int Contact id.
	 */
	public static function upsert( $email, $name = '', $phone = '' ) {
		global $wpdb;
		$email = strtolower( sanitize_email( $email ) );
		if ( ! is_email( $email ) ) {
			return 0;
		}
		$existing = self::by_email( $email );
		if ( $existing ) {
			$upd = array( 'updated_at' => MAM_Util::now() );
			if ( '' !== $name ) {
				$upd['name'] = $name;
			}
			if ( '' !== $phone ) {
				$upd['phone'] = $phone;
			}
			$wpdb->update( self::table(), $upd, array( 'id' => $existing->id ) );
			return (int) $existing->id;
		}
		$wpdb->insert(
			self::table(),
			array(
				'email'      => $email,
				'name'       => mb_substr( $name, 0, 255 ),
				'phone'      => mb_substr( $phone, 0, 50 ),
				'created_at' => MAM_Util::now(),
				'updated_at' => MAM_Util::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/** Delete a contact and everything linked to it (used for erasure requests). */
	public static function erase( $id ) {
		global $wpdb;
		$id  = (int) $id;
		$p   = $wpdb->prefix . 'mam_';
		$eids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$p}entries WHERE contact_id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $eids as $eid ) {
			$wpdb->delete( $p . 'email_log', array( 'entry_id' => (int) $eid ) );
			$wpdb->delete( $p . 'webhook_log', array( 'entry_id' => (int) $eid ) );
		}
		MAM_Uploads::delete_for_entries( $eids );
		$wpdb->delete( $p . 'entries', array( 'contact_id' => $id ) );
		$wpdb->delete( $p . 'activity', array( 'contact_id' => $id ) );
		$wpdb->delete( $p . 'contacts', array( 'id' => $id ) );
	}
}

/**
 * Activity log: submissions, status changes and notes, shown as a timeline.
 */
class MAM_Activity {

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mam_activity';
	}

	public static function add( $type, $message, $contact_id = 0, $entry_id = 0, $user_id = 0 ) {
		global $wpdb;
		$wpdb->insert(
			self::table(),
			array(
				'contact_id' => (int) $contact_id,
				'entry_id'   => (int) $entry_id,
				'user_id'    => (int) $user_id,
				'type'       => sanitize_key( $type ),
				'message'    => $message,
				'created_at' => MAM_Util::now(),
			)
		);
	}

	/** Timeline for an entry and/or contact, newest first. */
	public static function timeline( $contact_id = 0, $entry_id = 0, $limit = 100 ) {
		global $wpdb;
		$where = array();
		$args  = array();
		if ( $contact_id ) {
			$where[] = 'contact_id = %d';
			$args[]  = (int) $contact_id;
		}
		if ( $entry_id ) {
			$where[] = 'entry_id = %d';
			$args[]  = (int) $entry_id;
		}
		if ( ! $where ) {
			return array();
		}
		$args[] = (int) $limit;
		$sql    = 'SELECT * FROM ' . self::table() . ' WHERE (' . implode( ' OR ', $where ) . ') ORDER BY id DESC LIMIT %d'; // phpcs:ignore WordPress.DB.PreparedSQL
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}
}
