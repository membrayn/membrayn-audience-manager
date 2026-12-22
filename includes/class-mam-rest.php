<?php
defined( 'ABSPATH' ) || exit;

/**
 * Admin-only REST routes used by the form builder.
 */
class MAM_Rest {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function permission() {
		return MAM_Util::can( 'mam_manage_forms' );
	}

	public static function routes() {
		register_rest_route(
			'mam/v1',
			'/admin/forms/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_form' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'save_form' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				),
			)
		);
	}

	public static function form_data( $form ) {
		return array(
			'id'       => (int) $form->id,
			'title'    => $form->title,
			'status'   => $form->status,
			'fields'   => $form->fields,
			'settings' => $form->settings,
		);
	}

	public static function get_form( $request ) {
		$form = MAM_Forms::get( (int) $request['id'] );
		if ( ! $form ) {
			return new WP_Error( 'mam_not_found', __( 'Form not found.', 'membrayn-audience-manager' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( self::form_data( $form ) );
	}

	public static function save_form( $request ) {
		$id = (int) $request['id'];
		if ( ! MAM_Forms::get( $id ) ) {
			return new WP_Error( 'mam_not_found', __( 'Form not found.', 'membrayn-audience-manager' ), array( 'status' => 404 ) );
		}
		$p = $request->get_json_params();
		if ( ! is_array( $p ) ) {
			return new WP_Error( 'mam_bad_request', __( 'Invalid request.', 'membrayn-audience-manager' ), array( 'status' => 400 ) );
		}
		MAM_Forms::save(
			$id,
			isset( $p['title'] ) && is_string( $p['title'] ) ? $p['title'] : '',
			isset( $p['status'] ) && is_string( $p['status'] ) ? $p['status'] : 'active',
			isset( $p['fields'] ) ? $p['fields'] : array(),
			isset( $p['settings'] ) ? $p['settings'] : array()
		);
		return rest_ensure_response( self::form_data( MAM_Forms::get( $id ) ) );
	}
}
