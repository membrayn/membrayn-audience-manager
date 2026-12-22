<?php
defined( 'ABSPATH' ) || exit;

/**
 * Hooks into the WordPress personal data export and erase tools
 * (Tools > Export Personal Data / Erase Personal Data).
 */
class MAM_Privacy {

	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	public static function register_exporter( $exporters ) {
		$exporters['membrayn-audience-manager'] = array(
			'exporter_friendly_name' => __( 'Membrayn Audience Manager', 'membrayn-audience-manager' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['membrayn-audience-manager'] = array(
			'eraser_friendly_name' => __( 'Membrayn Audience Manager', 'membrayn-audience-manager' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	public static function export( $email, $page = 1 ) {
		global $wpdb;
		$items   = array();
		$contact = MAM_Contacts::by_email( $email );
		if ( $contact ) {
			$entries = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mam_entries WHERE contact_id = %d ORDER BY id ASC", $contact->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $entries as $e ) {
				$data = array(
					array( 'name' => __( 'Submitted', 'membrayn-audience-manager' ), 'value' => $e->created_at . ' UTC' ),
				);
				$rows = json_decode( (string) $e->data, true );
				foreach ( (array) $rows as $r ) {
					$data[] = array(
						'name'  => isset( $r['label'] ) ? (string) $r['label'] : '',
						'value' => isset( $r['value'] ) ? MAM_Util::flat( $r['value'] ) : '',
					);
				}
				$items[] = array(
					'group_id'    => 'mam-entries',
					'group_label' => __( 'Form submissions', 'membrayn-audience-manager' ),
					'item_id'     => 'mam-entry-' . $e->id,
					'data'        => $data,
				);
			}
		}
		return array( 'data' => $items, 'done' => true );
	}

	public static function erase( $email, $page = 1 ) {
		$contact = MAM_Contacts::by_email( $email );
		if ( $contact ) {
			MAM_Contacts::erase( $contact->id );
			return array( 'items_removed' => true, 'items_retained' => false, 'messages' => array(), 'done' => true );
		}
		return array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true );
	}

	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Membrayn Audience Manager',
			wp_kses_post(
				'<p class="privacy-policy-tutorial">' . __( 'Forms built with this plugin store what visitors submit (and optionally an anonymised IP address) in your own WordPress database. No data is sent to Membrayn or any third party unless you enable an integration such as Cloudflare Turnstile.', 'membrayn-audience-manager' ) . '</p>'
			)
		);
	}
}
