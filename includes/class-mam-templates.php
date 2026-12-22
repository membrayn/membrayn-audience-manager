<?php
defined( 'ABSPATH' ) || exit;

/**
 * Starter form templates. Add your own with the `mam_form_templates` filter.
 */
class MAM_Templates {

	private static function f( $n, $type, $label, $extra = array() ) {
		return array_merge(
			array(
				'id'    => 'f_' . $n,
				'type'  => $type,
				'label' => $label,
				'key'   => sanitize_key( $label ),
			),
			$extra
		);
	}

	private static function consent( $n ) {
		return self::f(
			$n,
			'consent',
			__( 'Consent', 'membrayn-audience-manager' ),
			array(
				'required' => true,
				'content'  => __( 'I agree that my details may be stored and used to respond to my request.', 'membrayn-audience-manager' ),
			)
		);
	}

	public static function all() {
		$t = array(
			'blank'       => array(
				'title'       => __( 'Blank form', 'membrayn-audience-manager' ),
				'description' => __( 'Start from scratch.', 'membrayn-audience-manager' ),
				'fields'      => array(),
			),
			'contact'     => array(
				'title'       => __( 'Contact form', 'membrayn-audience-manager' ),
				'description' => __( 'Name, email, phone and message.', 'membrayn-audience-manager' ),
				'fields'      => array(
					self::f( 1, 'text', __( 'Name', 'membrayn-audience-manager' ), array( 'required' => true, 'width' => 50, 'key' => 'name' ) ),
					self::f( 2, 'email', __( 'Email', 'membrayn-audience-manager' ), array( 'required' => true, 'width' => 50, 'key' => 'email' ) ),
					self::f( 3, 'phone', __( 'Phone', 'membrayn-audience-manager' ), array( 'key' => 'phone' ) ),
					self::f( 4, 'textarea', __( 'Message', 'membrayn-audience-manager' ), array( 'required' => true, 'key' => 'message' ) ),
					self::consent( 5 ),
				),
			),
			'enquiry'     => array(
				'title'       => __( 'Business enquiry', 'membrayn-audience-manager' ),
				'description' => __( 'Enquiry type with conditional detail field.', 'membrayn-audience-manager' ),
				'fields'      => array(
					self::f( 1, 'text', __( 'Full name', 'membrayn-audience-manager' ), array( 'required' => true, 'width' => 50, 'key' => 'name' ) ),
					self::f( 2, 'email', __( 'Email', 'membrayn-audience-manager' ), array( 'required' => true, 'width' => 50, 'key' => 'email' ) ),
					self::f( 3, 'phone', __( 'Phone', 'membrayn-audience-manager' ), array( 'width' => 50, 'key' => 'phone' ) ),
					self::f(
						4,
						'select',
						__( 'Enquiry type', 'membrayn-audience-manager' ),
						array(
							'required' => true,
							'width'    => 50,
							'key'      => 'enquiry_type',
							'options'  => array( 'General question', 'Quotation', 'Support', 'Other' ),
						)
					),
					self::f(
						5,
						'text',
						__( 'Please specify', 'membrayn-audience-manager' ),
						array(
							'key'   => 'other_detail',
							'logic' => array(
								'match' => 'all',
								'rules' => array( array( 'field' => 'f_4', 'op' => 'is', 'value' => 'Other' ) ),
							),
						)
					),
					self::f( 6, 'textarea', __( 'How can we help?', 'membrayn-audience-manager' ), array( 'required' => true, 'key' => 'message' ) ),
					self::consent( 7 ),
				),
			),
			'appointment' => array(
				'title'       => __( 'Appointment request', 'membrayn-audience-manager' ),
				'description' => __( 'Service, preferred date and time.', 'membrayn-audience-manager' ),
				'fields'      => array(
					self::f( 1, 'text', __( 'Name', 'membrayn-audience-manager' ), array( 'required' => true, 'width' => 50, 'key' => 'name' ) ),
					self::f( 2, 'phone', __( 'Phone', 'membrayn-audience-manager' ), array( 'required' => true, 'width' => 50, 'key' => 'phone' ) ),
					self::f( 3, 'email', __( 'Email', 'membrayn-audience-manager' ), array( 'key' => 'email' ) ),
					self::f( 4, 'select', __( 'Service', 'membrayn-audience-manager' ), array( 'required' => true, 'key' => 'service', 'options' => array( 'Consultation', 'Follow-up', 'Other' ) ) ),
					self::f( 5, 'date', __( 'Preferred date', 'membrayn-audience-manager' ), array( 'required' => true, 'width' => 50, 'key' => 'preferred_date' ) ),
					self::f( 6, 'time', __( 'Preferred time', 'membrayn-audience-manager' ), array( 'width' => 50, 'key' => 'preferred_time' ) ),
					self::f( 7, 'textarea', __( 'Notes', 'membrayn-audience-manager' ), array( 'key' => 'notes' ) ),
					self::consent( 8 ),
				),
			),
			'quote'       => array(
				'title'       => __( 'Multi-step quote request', 'membrayn-audience-manager' ),
				'description' => __( 'Two steps: contact details, then project details.', 'membrayn-audience-manager' ),
				'fields'      => array(
					self::f( 1, 'step', __( 'Your details', 'membrayn-audience-manager' ) ),
					self::f( 2, 'text', __( 'Name', 'membrayn-audience-manager' ), array( 'required' => true, 'width' => 50, 'key' => 'name' ) ),
					self::f( 3, 'email', __( 'Email', 'membrayn-audience-manager' ), array( 'required' => true, 'width' => 50, 'key' => 'email' ) ),
					self::f( 4, 'phone', __( 'Phone', 'membrayn-audience-manager' ), array( 'key' => 'phone' ) ),
					self::f( 5, 'step', __( 'Your project', 'membrayn-audience-manager' ) ),
					self::f( 6, 'checkbox', __( 'What do you need?', 'membrayn-audience-manager' ), array( 'key' => 'services', 'options' => array( 'Design', 'Development', 'Marketing', 'Support' ) ) ),
					self::f( 7, 'select', __( 'Budget', 'membrayn-audience-manager' ), array( 'width' => 50, 'key' => 'budget', 'options' => array( 'Under 100k', '100k to 500k', '500k to 1M', 'Above 1M' ) ) ),
					self::f( 8, 'date', __( 'Target start date', 'membrayn-audience-manager' ), array( 'width' => 50, 'key' => 'start_date' ) ),
					self::f( 9, 'textarea', __( 'Project details', 'membrayn-audience-manager' ), array( 'key' => 'details' ) ),
					self::consent( 10 ),
				),
			),
			'feedback'    => array(
				'title'       => __( 'Feedback form', 'membrayn-audience-manager' ),
				'description' => __( 'Rating and comments. Name and email are optional.', 'membrayn-audience-manager' ),
				'fields'      => array(
					self::f( 1, 'radio', __( 'How would you rate us?', 'membrayn-audience-manager' ), array( 'required' => true, 'key' => 'rating', 'options' => array( 'Excellent', 'Good', 'Average', 'Poor' ) ) ),
					self::f( 2, 'textarea', __( 'Comments', 'membrayn-audience-manager' ), array( 'key' => 'comments' ) ),
					self::f( 3, 'text', __( 'Name (optional)', 'membrayn-audience-manager' ), array( 'width' => 50, 'key' => 'name' ) ),
					self::f( 4, 'email', __( 'Email (optional)', 'membrayn-audience-manager' ), array( 'width' => 50, 'key' => 'email' ) ),
				),
			),
		);
		return apply_filters( 'mam_form_templates', $t );
	}

	/**
	 * Create a form from a template.
	 *
	 * @return int New form id, or 0.
	 */
	public static function create( $slug ) {
		$all = self::all();
		if ( ! isset( $all[ $slug ] ) ) {
			return 0;
		}
		$t        = $all[ $slug ];
		$settings = array( 'notifications' => MAM_Forms::default_notifications() );
		return MAM_Forms::save( 0, $t['title'], 'active', $t['fields'], $settings );
	}
}
