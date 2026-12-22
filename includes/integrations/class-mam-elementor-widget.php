<?php
defined( 'ABSPATH' ) || exit;

/**
 * Elementor widget (Elementor 3.5 or newer). Loaded only after Elementor has
 * registered its base classes, from the elementor/widgets/register hook.
 */
class MAM_Elementor_Widget extends \Elementor\Widget_Base {

	public function get_name() {
		return 'membrayn_form';
	}

	public function get_title() {
		return 'Membrayn Form';
	}

	public function get_icon() {
		return 'eicon-form-horizontal';
	}

	public function get_categories() {
		return array( 'general' );
	}

	public function get_keywords() {
		return array( 'form', 'contact', 'enquiry', 'membrayn' );
	}

	protected function register_controls() {
		$options = array( '' => __( 'Select a form', 'membrayn-audience-manager' ) );
		foreach ( MAM_Forms::all() as $f ) {
			$options[ $f->id ] = $f->title;
		}
		$this->start_controls_section( 'section_form', array( 'label' => __( 'Form', 'membrayn-audience-manager' ) ) );
		$this->add_control(
			'form_id',
			array(
				'label'   => __( 'Form', 'membrayn-audience-manager' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'options' => $options,
				'default' => '',
			)
		);
		$this->end_controls_section();
	}

	protected function render() {
		$id = (int) $this->get_settings_for_display( 'form_id' );
		if ( $id ) {
			echo MAM_Renderer::render( $id ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside the renderer.
		} elseif ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo '<p>' . esc_html__( 'Choose a form in the widget settings.', 'membrayn-audience-manager' ) . '</p>';
		}
	}
}
